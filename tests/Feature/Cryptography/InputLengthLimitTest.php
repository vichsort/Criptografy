<?php

namespace Tests\Feature\Cryptography;

use Tests\TestCase;

/**
 * The API is public, so "input" has a maximum length: without it, the only
 * ceiling would be PHP's post_max_size, and a single request could make the
 * classical ciphers loop over megabytes of text.
 */
final class InputLengthLimitTest extends TestCase
{
    public function test_default_limit_is_65536_characters(): void
    {
        $this->assertSame(65536, config()->integer('app.api_max_input_length'));
    }

    public function test_input_at_the_limit_is_accepted(): void
    {
        config(['app.api_max_input_length' => 10]);

        $this->postJson('/api/hash', ['algorithm' => 'sha-256', 'input' => str_repeat('a', 10)])
            ->assertOk()
            ->assertJsonPath('result', hash('sha256', str_repeat('a', 10)));
    }

    public function test_input_over_the_limit_is_rejected_with_422(): void
    {
        config(['app.api_max_input_length' => 10]);

        $this->postJson('/api/hash', ['algorithm' => 'sha-256', 'input' => str_repeat('a', 11)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['input' => 'The input field must not be greater than 10 characters.']);
    }

    public function test_limit_counts_characters_not_bytes(): void
    {
        config(['app.api_max_input_length' => 10]);

        // 10 characters, 20 bytes in UTF-8.
        $input = str_repeat('é', 10);

        $this->postJson('/api/encode', ['algorithm' => 'base64', 'input' => $input])
            ->assertOk()
            ->assertJsonPath('result', base64_encode($input));
    }

    public function test_limit_applies_to_every_operation(): void
    {
        config(['app.api_max_input_length' => 3]);

        $requests = [
            '/api/encrypt' => ['algorithm' => 'caesar', 'input' => 'abcd', 'options' => ['shift' => 3]],
            '/api/decrypt' => ['algorithm' => 'caesar', 'input' => 'abcd', 'options' => ['shift' => 3]],
            '/api/hash' => ['algorithm' => 'sha-512', 'input' => 'abcd'],
            '/api/encode' => ['algorithm' => 'hex', 'input' => 'abcd'],
            '/api/decode' => ['algorithm' => 'hex', 'input' => 'abcd'],
        ];

        foreach ($requests as $uri => $body) {
            $this->postJson($uri, $body)->assertStatus(422)->assertJsonValidationErrors('input');
        }
    }
}
