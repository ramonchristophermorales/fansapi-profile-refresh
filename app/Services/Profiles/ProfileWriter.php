<?php

namespace App\Services\Profiles;

use App\Models\Profile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only code that writes profile data. Each statement compares the revision
 * inside the database, so concurrent or late responses cannot overwrite newer data.
 */
class ProfileWriter
{
    /** Reserve an ordering number BEFORE a request, for upstreams without a revision. */
    public function nextSequence(int $profileId): int
    {
        return (int) DB::selectOne(
            'update profiles set request_sequence = request_sequence + 1 where id = ? returning request_sequence',
            [$profileId],
        )->request_sequence;
    }

    /** @return 'updated'|'unchanged'|'stale' */
    public function apply(int $profileId, ProfileSnapshot $snapshot, ?int $sequence): string
    {
        $source = $snapshot->revision === null ? 'sequence' : 'upstream';
        $revision = $snapshot->revision ?? $sequence;

        // The two kinds of revision are never compared with each other.
        $sameKind = fn (): Builder => DB::table('profiles')->where('id', $profileId)
            ->where(fn ($q) => $q->whereNull('revision_source')->orWhere('revision_source', $source));

        $updated = $sameKind()
            ->where(fn ($q) => $q->whereNull('revision')->orWhere('revision', '<', $revision))
            ->update($snapshot->attributes + [
                'likes' => $snapshot->likes,
                'revision' => $revision,
                'revision_source' => $source,
            ] + $this->success($snapshot->likes));

        if ($updated) {
            return 'updated';
        }

        $stored = Profile::find($profileId);
        if ($stored->revision === $revision && $stored->revision_source === $source) {
            if ($stored->likes !== $snapshot->likes) {
                Log::channel('refresh')->warning('revision_conflict', [
                    'profile_id' => $profileId, 'revision' => $revision,
                    'stored_likes' => $stored->likes, 'received_likes' => $snapshot->likes,
                ]);
            }
            // Same version confirmed. Guarded again in case a newer one has just landed.
            $sameKind()->where('revision', $revision)->update($this->success($stored->likes));

            return 'unchanged';
        }

        return 'stale';
    }

    /** @return array<string, mixed> */
    private function success(int $likes): array
    {
        $hours = $likes > config('refresh.popular_likes_threshold')
            ? config('refresh.popular_interval_hours')
            : config('refresh.default_interval_hours');

        return ['last_succeeded_at' => now(), 'next_refresh_at' => now()->addHours($hours), 'updated_at' => now()];
    }
}
