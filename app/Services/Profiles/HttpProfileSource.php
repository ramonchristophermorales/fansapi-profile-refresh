<?php

namespace App\Services\Profiles;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Shared transport: request, classify the failure, decode. Subclasses validate the payload. */
abstract class HttpProfileSource implements ProfileSource
{
    public function __construct(protected string $baseUrl) {}

    /**
     * @param  array<string, mixed>  $json
     *
     * @throws UpstreamException
     */
    abstract protected function parse(array $json, string $username): ProfileSnapshot;

    public function fetch(string $username): ProfileSnapshot
    {
        try {
            $response = Http::connectTimeout(config('refresh.connect_timeout'))
                ->timeout(config('refresh.http_timeout'))
                ->withoutRedirecting()
                ->get("{$this->baseUrl}/profiles/".rawurlencode($username));
        } catch (ConnectionException) {
            throw new UpstreamException(FailureKind::Transient, 'timeout or connection failure');
        }

        $this->rejectFailures($response);

        $body = $response->body();
        if (strlen($body) > config('refresh.max_response_bytes')) {
            throw new UpstreamException(FailureKind::Malformed, 'response too large', $response->status());
        }

        $json = json_decode($body, true);
        if (! is_array($json)) {
            throw new UpstreamException(FailureKind::Malformed, 'body is not a JSON object', $response->status());
        }

        return $this->parse($json, $username);
    }

    private function rejectFailures(Response $response): void
    {
        $status = $response->status();

        if ($status === 200) {
            return;
        }

        // 401/403 and bot challenges mean we are being blocked: slow down. It does not mean the profile is gone.
        if (in_array($status, [401, 403, 429], true)) {
            $retryAfter = $response->header('Retry-After');

            throw new UpstreamException(
                FailureKind::RateLimited,
                $status === 429 ? 'rate limited' : 'blocked or challenged',
                $status,
                ctype_digit($retryAfter) ? (int) $retryAfter : null,
            );
        }

        $kind = match (true) {
            $status >= 500, $status === 408 => FailureKind::Transient,
            $status >= 400 => FailureKind::Permanent,
            default => FailureKind::Malformed,
        };

        throw new UpstreamException($kind, "HTTP {$status}", $status);
    }

    /** A whole number, zero or more. Strings, floats, booleans and null are rejected. */
    protected function count(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 0) {
            throw new UpstreamException(FailureKind::Malformed, "{$field} is not a non-negative integer", 200);
        }

        return $value;
    }
}
