<?php

namespace App\Services\Profiles;

use RuntimeException;

class UpstreamException extends RuntimeException
{
    public function __construct(
        public readonly FailureKind $kind,
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
