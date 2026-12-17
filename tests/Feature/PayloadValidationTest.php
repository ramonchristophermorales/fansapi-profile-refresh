<?php

namespace Tests\Feature;

use App\Services\Profiles\BrowserProfileSource;
use App\Services\Profiles\FailureKind;
use App\Services\Profiles\SimulatedProfileSource;
use App\Services\Profiles\UpstreamException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PayloadValidationTest extends TestCase
{
    public static function validBodies(): array
    {
        return [
            'old format' => ['{"likes":120000,"revision":10}', 120000],
            'new format' => ['{"profile":{"likes":121000},"revision":11}', 121000],
            'explicit zero' => ['{"likes":0,"revision":1}', 0],
            'both, agreeing' => ['{"likes":5,"profile":{"likes":5},"revision":1}', 5],
        ];
    }

    #[DataProvider('validBodies')]
    public function test_accepts(string $body, int $likes): void
    {
        Http::fake(['*' => Http::response($body)]);

        $this->assertSame($likes, (new SimulatedProfileSource('http://sim'))->fetch('example')->likes);
    }

    public static function invalidBodies(): array
    {
        return [
            'missing likes' => ['{"profile":{},"revision":11}'],
            'null' => ['{"likes":null,"revision":11}'],
            'negative' => ['{"likes":-1,"revision":11}'],
            'numeric string' => ['{"likes":"121000","revision":11}'],
            'float' => ['{"likes":1.5,"revision":11}'],
            'conflicting' => ['{"likes":1,"profile":{"likes":2},"revision":11}'],
            'no revision' => ['{"likes":1}'],
            'empty body' => [''],
            'html challenge' => ['<html>Just a moment...</html>'],
            'truncated json' => ['{"likes":12'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_rejects_as_malformed(string $body): void
    {
        Http::fake(['*' => Http::response($body)]);

        try {
            (new SimulatedProfileSource('http://sim'))->fetch('example');
            $this->fail('accepted an invalid body');
        } catch (UpstreamException $e) {
            $this->assertSame(FailureKind::Malformed, $e->kind);
        }
    }

    public function test_maps_the_captured_live_response(): void
    {
        Http::fake(['*' => Http::response(file_get_contents(base_path('tests/Fixtures/live/profile-response.json')))]);

        $snapshot = (new BrowserProfileSource('http://browser'))->fetch('madison420ivy');

        $this->assertSame(617348, $snapshot->likes, 'must be likes received (favoritedCount), not likes given');
        $this->assertNull($snapshot->revision);
        $this->assertSame(5140520, $snapshot->attributes['upstream_id']);
        $this->assertSame(723, $snapshot->attributes['photos_count']);
    }

    public function test_rejects_a_live_response_for_another_profile(): void
    {
        Http::fake(['*' => Http::response('{"id":1,"username":"someone-else","favoritedCount":5}')]);

        $this->expectException(UpstreamException::class);
        (new BrowserProfileSource('http://browser'))->fetch('madison420ivy');
    }
}
