<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The three upstream changes from the brief, against a profile holding 120,000 likes at revision 10. */
class IncidentReproductionTest extends TestCase
{
    public function test_new_response_format_stores_the_nested_likes(): void
    {
        $profile = $this->refreshWith(Http::response($this->fixture('new-format.json')));

        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
    }

    public function test_http_429_keeps_data_and_is_not_a_success(): void
    {
        $this->assertLastGoodDataKept($this->refreshWith(Http::response(['error' => 'rate_limited'], 429)));
    }

    public function test_http_500_with_empty_body_keeps_data_and_is_not_a_success(): void
    {
        $this->assertLastGoodDataKept($this->refreshWith(Http::response('', 500)));
    }

    private function refreshWith($response): Profile
    {
        $profile = $this->makeProfile([
            'likes' => 120000, 'revision' => 10, 'revision_source' => 'upstream',
            'last_succeeded_at' => now()->subDay(),
        ]);
        Http::fake(['*' => $response]);

        $job = (new RefreshProfile($profile->id, $profile->account_id, $profile->username))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $profile->refresh();
    }

    private function assertLastGoodDataKept(Profile $profile): void
    {
        $this->assertSame(120000, $profile->likes, 'last valid likes were overwritten');
        $this->assertSame(10, $profile->revision);
        $this->assertTrue($profile->last_succeeded_at->lt(now()->subHour()), 'a failed request was recorded as a successful refresh');
    }
}
