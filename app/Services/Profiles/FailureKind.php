<?php

namespace App\Services\Profiles;

enum FailureKind: string
{
    case RateLimited = 'rate_limited';
    case Transient = 'transient';
    case Malformed = 'malformed';
    case Permanent = 'permanent';
}
