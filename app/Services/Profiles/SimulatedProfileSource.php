<?php

namespace App\Services\Profiles;

/** The incident format from the brief: likes at the top level or inside profile, plus a revision. */
class SimulatedProfileSource extends HttpProfileSource
{
    public function hasUpstreamRevision(): bool
    {
        return true;
    }

    protected function parse(array $json, string $username): ProfileSnapshot
    {
        $found = [];
        if (array_key_exists('likes', $json)) {
            $found[] = $this->count($json['likes'], 'likes');
        }
        if (is_array($json['profile'] ?? null) && array_key_exists('likes', $json['profile'])) {
            $found[] = $this->count($json['profile']['likes'], 'profile.likes');
        }

        if ($found === []) {
            throw new UpstreamException(FailureKind::Malformed, 'likes is missing', 200);
        }
        if (count(array_unique($found)) > 1) {
            throw new UpstreamException(FailureKind::Malformed, 'likes and profile.likes disagree', 200);
        }

        $revision = $this->count($json['revision'] ?? null, 'revision');

        return new ProfileSnapshot(likes: $found[0], revision: $revision);
    }
}
