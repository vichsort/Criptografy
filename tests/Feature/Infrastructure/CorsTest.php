<?php

namespace Tests\Feature\Infrastructure;

use Tests\TestCase;

/**
 * The API is called from a browser frontend on another origin. Besides
 * allowing the requests, CORS decides which response headers the frontend's
 * JavaScript can read and how long the browser may skip the preflight.
 */
final class CorsTest extends TestCase
{
    private const ORIGIN = 'https://frontend.example';

    public function test_preflight_can_be_cached_by_the_browser(): void
    {
        // Without it, every operation costs two requests (OPTIONS + POST).
        $response = $this->withHeaders([
            'Origin' => self::ORIGIN,
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'Content-Type',
        ])->options('/api/encrypt');

        $response->assertStatus(204);
        $response->assertHeader('Access-Control-Max-Age', '86400');
    }

    public function test_rate_limit_headers_are_readable_by_the_frontend(): void
    {
        $response = $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/hash', ['algorithm' => 'sha-256', 'input' => 'a']);

        $response->assertOk();
        $this->assertExposes($response->headers->get('Access-Control-Expose-Headers'), [
            'Retry-After',
            'X-RateLimit-Limit',
            'X-RateLimit-Remaining',
        ]);
    }

    public function test_rate_limited_response_keeps_cors_headers_and_retry_after(): void
    {
        // The frontend can only show the exact cooldown if it can read the
        // 429 at all, and Retry-After on it.
        config(['app.api_rate_limit' => 1]);

        $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/hash', ['algorithm' => 'sha-256', 'input' => 'a'])
            ->assertOk();

        $response = $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/hash', ['algorithm' => 'sha-256', 'input' => 'a']);

        $response->assertStatus(429);
        $response->assertHeader('Access-Control-Allow-Origin', '*');
        $response->assertHeader('Retry-After');
        $this->assertExposes($response->headers->get('Access-Control-Expose-Headers'), ['Retry-After']);
    }

    public function test_status_route_is_readable_cross_origin(): void
    {
        // The frontend shows the API status and version from GET /.
        $this->withHeader('Origin', self::ORIGIN)
            ->getJson('/')
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertExposes(?string $header, array $expected): void
    {
        $this->assertNotNull($header, 'Access-Control-Expose-Headers is missing');

        $exposed = array_map(
            fn (string $name): string => strtolower(trim($name)),
            explode(',', $header),
        );

        foreach ($expected as $name) {
            $this->assertContains(strtolower($name), $exposed, "{$name} is not exposed");
        }
    }
}
