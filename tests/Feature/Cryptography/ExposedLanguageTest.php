<?php

namespace Tests\Feature\Cryptography;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Everything the API exposes (error messages and algorithm metadata) is in
 * English, the system's default language.
 */
final class ExposedLanguageTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function errorMessages(): iterable
    {
        yield 'algorithm not found' => [
            '/api/encrypt', ['algorithm' => 'nope', 'input' => 'a'],
            'Algorithm "nope" does not exist.',
        ];
        yield 'unsupported operation' => [
            '/api/encrypt', ['algorithm' => 'sha-256', 'input' => 'a'],
            'Algorithm "sha-256" does not support the "encrypt" operation.',
        ];
        yield 'non-text result' => [
            '/api/decode', ['algorithm' => 'hex', 'input' => 'ff'],
            'The operation result is not valid UTF-8 text (it contains binary bytes) and cannot be represented in the JSON response.',
        ];
        yield 'caesar missing shift' => [
            '/api/encrypt', ['algorithm' => 'caesar', 'input' => 'a'],
            'The "shift" option is required for the Caesar algorithm.',
        ];
        yield 'caesar invalid shift' => [
            '/api/encrypt', ['algorithm' => 'caesar', 'input' => 'a', 'options' => ['shift' => '--3']],
            'The "shift" option must be an integer. Received: --3',
        ];
        yield 'vigenere missing key' => [
            '/api/encrypt', ['algorithm' => 'vigenere', 'input' => 'a'],
            'The "key" option is required for the Vigenère algorithm.',
        ];
        yield 'vigenere invalid key' => [
            '/api/encrypt', ['algorithm' => 'vigenere', 'input' => 'a', 'options' => ['key' => 'abc1']],
            'The Vigenère key must contain only letters (A-Z). Received: "abc1"',
        ];
        yield 'hill invalid key format' => [
            '/api/encrypt', ['algorithm' => 'hill', 'input' => 'a', 'options' => ['key' => 'abc']],
            'The Hill key must be a square matrix (an array of arrays) of integers. Example: [[3, 3], [2, 5]].',
        ];
        yield 'hill non-invertible key' => [
            '/api/encrypt', ['algorithm' => 'hill', 'input' => 'a', 'options' => ['key' => [[2, 4], [6, 8]]]],
            'The key matrix is not invertible modulo 26: det(K) = 18 and gcd(18, 26) != 1. Choose a matrix whose determinant is coprime with 26.',
        ];
        yield 'aes missing key' => [
            '/api/encrypt', ['algorithm' => 'aes-256-gcm', 'input' => 'a'],
            'The "key" option is required for the AES-256-GCM algorithm.',
        ];
        yield 'vigenere key too long' => [
            '/api/encrypt', ['algorithm' => 'vigenere', 'input' => 'a', 'options' => ['key' => str_repeat('A', 257)]],
            'The Vigenère key must be at most 256 characters long.',
        ];
        yield 'aes key too long' => [
            '/api/encrypt', ['algorithm' => 'aes-256-gcm', 'input' => 'a', 'options' => ['key' => str_repeat('k', 257)]],
            'The AES-256-GCM key must be at most 256 characters long.',
        ];
        yield 'aes decryption failed' => [
            '/api/decrypt', ['algorithm' => 'aes-256-gcm', 'input' => base64_encode(str_repeat('x', 40)), 'options' => ['key' => 'k']],
            'Decryption failed: wrong key or corrupted/tampered data (the GCM authentication tag does not match).',
        ];
        yield 'base64 invalid input' => [
            '/api/decode', ['algorithm' => 'base64', 'input' => '***'],
            'The input is not a valid Base64 string.',
        ];
        yield 'hex invalid input' => [
            '/api/decode', ['algorithm' => 'hex', 'input' => 'xyz'],
            'The input is not a valid hexadecimal string (it must contain only 0-9, a-f or A-F, with an even number of characters).',
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('errorMessages')]
    public function test_error_messages_are_in_english(string $uri, array $body, string $expected): void
    {
        $this->postJson($uri, $body)->assertJsonPath('message', $expected);
    }

    public function test_framework_validation_messages_are_in_english(): void
    {
        $this->postJson('/api/encrypt', ['input' => 'a'])
            ->assertJsonPath('errors.algorithm.0', 'The algorithm field is required.');
    }

    public function test_algorithm_descriptions_are_in_english(): void
    {
        // English descriptions need no accents; a non-ASCII character here
        // almost always means untranslated text was left behind.
        foreach ($this->listedAlgorithms() as $algorithm) {
            ['id' => $id, 'description' => $description] = $algorithm;
            $this->assertIsString($id);
            $this->assertIsString($description);

            $this->assertTrue(
                mb_check_encoding($description, 'ASCII'),
                "Description of \"{$id}\" contains non-ASCII text: {$description}",
            );
        }
    }

    public function test_option_titles_and_descriptions_are_in_english(): void
    {
        $checked = 0;

        foreach ($this->listedAlgorithms() as $algorithm) {
            $id = $algorithm['id'];
            $properties = data_get($algorithm, 'options.properties');
            $this->assertIsString($id);
            $this->assertIsArray($properties);

            foreach ($properties as $name => $option) {
                foreach (['title', 'description'] as $field) {
                    $text = data_get($option, $field);
                    $this->assertIsString($text, "{$id}.{$name}.{$field} is missing");
                    $this->assertTrue(mb_check_encoding($text, 'ASCII'), "{$id}.{$name}.{$field} contains non-ASCII text: {$text}");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
    }
}
