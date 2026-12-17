<?php

namespace App\Services\Profiles;

use InvalidArgumentException;

class ProfileSources
{
    public function for(string $source): ProfileSource
    {
        return match ($source) {
            'live' => new BrowserProfileSource(config('refresh.sources.live')),
            'sim' => new SimulatedProfileSource(config('refresh.sources.sim')),
            default => throw new InvalidArgumentException("Unknown profile source {$source}"),
        };
    }
}
