<?php

namespace App\Services\Profiles;

interface ProfileSource
{
    /** True when each response carries the upstream's own strictly increasing revision. */
    public function hasUpstreamRevision(): bool;

    /** @throws UpstreamException */
    public function fetch(string $username): ProfileSnapshot;
}
