<?php

namespace App\Services\Profiles;

/** A response that has passed validation. Nothing else may be written to a profile. */
final readonly class ProfileSnapshot
{
    /**
     * @param  int|null  $revision  null when the upstream does not version its responses
     * @param  array<string, mixed>  $attributes  profile columns present in the response
     */
    public function __construct(
        public int $likes,
        public ?int $revision = null,
        public array $attributes = [],
        public int $httpStatus = 200,
    ) {}
}
