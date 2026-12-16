<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The auth middleware reuses pizzasys's definite answer for a while (services.auth_server.cache_ttl)
 * instead of asking it on every request; an "unavailable" answer is never reused.
 */
class AuthVerifyCacheTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAuthServer();
        config(['services.auth_server.cache_ttl' => 30]);
        User::factory()->create(['id' => 42, 'name' => 'Maria Manager']);
        Store::create(['id' => 7, 'store_number' => '1001']);
    }

    private function mine()
    {
        return $this->getJson('/api/usage/mine?'.http_build_query(['from' => '2026-12-10T00:00:00Z', 'to' => '2026-12-10T12:00:00Z']), $this->headers());
    }

    public function test_the_same_request_again_does_not_ask_pizzasys_again(): void
    {
        $this->mine()->assertOk();
        $this->mine()->assertOk();
        $this->mine()->assertOk();

        Http::assertSentCount(1);
    }

    public function test_an_unavailable_answer_is_not_reused(): void
    {
        // A second auth host that is overloaded (the first fake stays registered for auth.test).
        config(['services.auth_server.base_url' => 'http://pizzasys-down.example']);
        Http::fake(['pizzasys-down.example/*' => Http::response('busy', 503)]);

        $this->mine()->assertStatus(503);
        $this->mine()->assertStatus(503);

        // Each request asked again.
        $this->assertGreaterThanOrEqual(2, count(Http::recorded(fn ($request) => str_contains($request->url(), 'pizzasys-down.example'))));
    }
}
