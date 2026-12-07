<?php

namespace Tests\Feature\Cryptography;

use Tests\TestCase;

/**
 * The API is public, so the request fields have maximum lengths: without
 * them, the only ceiling would be PHP's post_max_size, and a single request
 * could make the classical ciphers loop over megabytes of text, or get
 * megabytes echoed back in an error message.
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

    public function test_non_string_input_gets_only_the_type_error(): void
    {
        config(['app.api_max_input_length' => 3]);

        $this->postJson('/api/hash', ['algorithm' => 'sha-256', 'input' => 12345])
            ->assertStatus(422)
            ->assertExactJson([
                'message' => 'The input field must be a string.',
                'errors' => ['input' => ['The input field must be a string.']],
            ]);
    }

    public function test_non_string_algorithm_gets_only_the_type_error(): void
    {
        // Without "bail", a list of 65 items would also break the length limit.
        $this->postJson('/api/hash', ['algorithm' => array_fill(0, 65, 'a'), 'input' => 'a'])
            ->assertStatus(422)
            ->assertExactJson([
                'message' => 'The algorithm field must be a string.',
                'errors' => ['algorithm' => ['The algorithm field must be a string.']],
            ]);
    }

    public function test_algorithm_id_at_the_maximum_length_reaches_the_registry(): void
    {
        $this->postJson('/api/hash', ['algorithm' => str_repeat('a', 64), 'input' => 'a'])
            ->assertNotFound();
    }

    public function test_algorithm_id_longer_than_the_maximum_is_rejected_without_being_echoed(): void
    {
        $algorithm = str_repeat('a', 65);

        $response = $this->postJson('/api/hash', ['algorithm' => $algorithm, 'input' => 'a']);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['algorithm' => 'The algorithm field must not be greater than 64 characters.']);
        $content = $response->getContent();
        $this->assertIsString($content);
        $this->assertStringNotContainsString($algorithm, $content);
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
