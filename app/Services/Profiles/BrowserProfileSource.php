<?php

namespace App\Services\Profiles;

use Carbon\CarbonImmutable;

/**
 * The live profile JSON, as captured by the browser service.
 * Field mapping was taken from tests/Fixtures/live/profile-response.json.
 */
class BrowserProfileSource extends HttpProfileSource
{
    public function hasUpstreamRevision(): bool
    {
        return false;
    }

    protected function parse(array $json, string $username): ProfileSnapshot
    {
        if (strcasecmp((string) ($json['username'] ?? ''), $username) !== 0) {
            throw new UpstreamException(FailureKind::Malformed, 'response is for a different or unnamed profile', 200);
        }

        // favoritedCount is likes received. favoritesCount is something else (likes given).
        $likes = $this->count($json['favoritedCount'] ?? null, 'favoritedCount');

        $attributes = [
            'upstream_id' => $this->count($json['id'] ?? null, 'id'),
            // Everything the page received, so no field is lost if we did not map it.
            'raw_profile' => json_encode($json),
        ];

        // Optional fields: an absent key keeps the stored value, an explicit null clears it.
        $strings = ['name' => 'name', 'about' => 'about', 'avatar' => 'avatar_url', 'header' => 'header_url', 'location' => 'location', 'website' => 'website'];
        $counts = ['postsCount' => 'posts_count', 'photosCount' => 'photos_count', 'videosCount' => 'videos_count', 'finishedStreamsCount' => 'streams_count', 'mediasCount' => 'medias_count'];

        foreach ($strings as $key => $column) {
            if (array_key_exists($key, $json)) {
                $attributes[$column] = $this->optional($json[$key], $key, is_string(...));
            }
        }
        foreach ($counts as $key => $column) {
            if (array_key_exists($key, $json)) {
                $attributes[$column] = $json[$key] === null ? null : $this->count($json[$key], $key);
            }
        }
        if (array_key_exists('isVerified', $json)) {
            $attributes['is_verified'] = $this->optional($json['isVerified'], 'isVerified', is_bool(...));
        }
        if (array_key_exists('subscribePrice', $json)) {
            $attributes['subscribe_price'] = $this->optional($json['subscribePrice'], 'subscribePrice', is_numeric(...));
        }
        if (array_key_exists('joinDate', $json)) {
            $date = $this->optional($json['joinDate'], 'joinDate', fn ($v) => is_string($v) && strtotime($v) !== false);
            $attributes['join_date'] = $date === null ? null : CarbonImmutable::parse($date)->utc();
        }

        return new ProfileSnapshot(likes: $likes, attributes: $attributes);
    }

    private function optional(mixed $value, string $field, callable $valid): mixed
    {
        if ($value !== null && ! $valid($value)) {
            throw new UpstreamException(FailureKind::Malformed, "{$field} has an unexpected type", 200);
        }

        return $value;
    }
}
