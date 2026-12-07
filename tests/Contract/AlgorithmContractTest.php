<?php

namespace Tests\Contract;

use App\Cryptography\Contracts\DescribesAlgorithm;
use App\Cryptography\Contracts\EncodingAlgorithm;
use App\Cryptography\Contracts\EncryptionAlgorithm;
use App\Cryptography\Contracts\HashAlgorithm;
use App\Cryptography\Contracts\InvalidAlgorithmOptionsException;
use App\Cryptography\Registry;
use Opis\JsonSchema\Validator;
use Tests\TestCase;

/**
 * Contract tests: for EVERY algorithm registered in the real Registry, they
 * check the behavior each interface promises. A new algorithm is covered
 * automatically once it is registered in CryptographyServiceProvider;
 * encryption algorithms only need an entry in encryptionFixtures().
 */
final class AlgorithmContractTest extends TestCase
{
    /** Texts that text-preserving algorithms must round-trip. */
    private const TEXT_SAMPLES = [
        '',
        'Attack at dawn',
        'Olá, mundo! Ação 100% 🚀',
        "  leading and trailing spaces  \n",
    ];

    /**
     * - options: valid options;
     * - invalid: options the algorithm rejects AND the schema can express
     *   (e.g. "non-invertible matrix" is left out: JSON Schema cannot
     *   compute a determinant);
     * - samples: when the algorithm does not preserve arbitrary text,
     *   samples from its message space. Hill: uppercase letters only, in a
     *   count that is a multiple of the block size (12 letters fit blocks
     *   of 2 to 6).
     *
     * @return array<string, array{options: array<string, mixed>, invalid: list<array<string, mixed>>, samples?: list<string>}>
     */
    private static function encryptionFixtures(): array
    {
        return [
            'caesar' => [
                'options' => ['shift' => 7],
                'invalid' => [[], ['shift' => 'abc'], ['shift' => '--3'], ['shift' => 3.5]],
            ],
            'vigenere' => [
                'options' => ['key' => 'LEMON'],
                'invalid' => [[], ['key' => ''], ['key' => 'abc1'], ['key' => 5], ['key' => str_repeat('A', 257)]],
            ],
            'hill' => [
                'options' => ['key' => [[3, 3], [2, 5]]],
                'invalid' => [
                    [],
                    ['key' => 'abc'],
                    ['key' => [[1]]],
                    ['key' => [[1, 2]]],
                    ['key' => [1, 2]],
                    ['key' => [[1, 2], [3]]],
                    ['key' => [[1.5, 2], [3, 4]]],
                    ['key' => [[1, 0, 0, 0, 0, 0, 0], [0, 1, 0, 0, 0, 0, 0], [0, 0, 1, 0, 0, 0, 0], [0, 0, 0, 1, 0, 0, 0], [0, 0, 0, 0, 1, 0, 0], [0, 0, 0, 0, 0, 1, 0], [0, 0, 0, 0, 0, 0, 1]]],
                ],
                'samples' => ['', 'ATTACKATDAWN'],
            ],
            'aes-256-gcm' => [
                // The shortest key accepted, checking the schema's minLength.
                'options' => ['key' => 'k'],
                'invalid' => [[], ['key' => ''], ['key' => 123], ['key' => str_repeat('k', 257)]],
            ],
        ];
    }

    private const SECURITY_LEVELS = ['educational', 'modern', 'not-applicable'];

    private const OPERATION_CONTRACTS = [
        EncryptionAlgorithm::class => 'encryption',
        HashAlgorithm::class => 'hashing',
        EncodingAlgorithm::class => 'encoding',
    ];

    public function test_every_algorithm_implements_exactly_one_operation_contract(): void
    {
        foreach ($this->algorithms() as $id => $algorithm) {
            $this->assertCount(
                1,
                $this->operationContractsOf($algorithm),
                "\"{$id}\" must implement exactly one of: ".implode(', ', array_keys(self::OPERATION_CONTRACTS)),
            );
        }
    }

    public function test_metadata_is_consistent_with_the_implemented_contract(): void
    {
        foreach ($this->algorithms() as $id => $algorithm) {
            $metadata = $algorithm->describe();
            $isEncryption = $algorithm instanceof EncryptionAlgorithm;
            $isHash = $algorithm instanceof HashAlgorithm;

            $this->assertSame($id, $metadata->id, "\"{$id}\": registry id and describe()->id differ");
            $this->assertSame(
                self::OPERATION_CONTRACTS[$this->operationContractsOf($algorithm)[0]],
                $metadata->category,
                "\"{$id}\": category does not match its contract",
            );
            $this->assertSame($isEncryption, $metadata->supportsEncryption, "\"{$id}\": supportsEncryption");
            $this->assertSame($isEncryption, $metadata->supportsDecryption, "\"{$id}\": supportsDecryption");
            $this->assertSame($isHash, $metadata->supportsHashing, "\"{$id}\": supportsHashing");
            $this->assertContains($metadata->securityLevel, self::SECURITY_LEVELS, "\"{$id}\": securityLevel");
            $this->assertNotSame('', trim($metadata->name), "\"{$id}\": empty name");
            $this->assertNotSame('', trim($metadata->description), "\"{$id}\": empty description");

            if (! $isEncryption) {
                $this->assertFalse($metadata->requiresKey, "\"{$id}\": only encryption algorithms take a key");
            }

            if ($algorithm instanceof EncodingAlgorithm) {
                $this->assertSame('not-applicable', $metadata->securityLevel, "\"{$id}\": encodings provide no security");
            }
        }
    }

    public function test_every_encryption_algorithm_has_a_contract_fixture(): void
    {
        foreach ($this->implementing(EncryptionAlgorithm::class) as $id => $algorithm) {
            $this->assertArrayHasKey(
                $id,
                self::encryptionFixtures(),
                "Add \"{$id}\" to encryptionFixtures() so its contract is verified.",
            );
        }
    }

    public function test_decrypt_reverses_encrypt(): void
    {
        foreach ($this->implementing(EncryptionAlgorithm::class) as $id => $algorithm) {
            $fixture = self::encryptionFixtures()[$id] ?? $this->fail("Missing fixture for \"{$id}\"");

            foreach ($fixture['samples'] ?? self::TEXT_SAMPLES as $plaintext) {
                $ciphertext = $algorithm->encrypt($plaintext, $fixture['options']);

                $this->assertSame(
                    $plaintext,
                    $algorithm->decrypt($ciphertext, $fixture['options']),
                    "\"{$id}\": decrypt(encrypt(x)) !== x for x = ".json_encode($plaintext),
                );
            }
        }
    }

    public function test_encryption_without_options_fails_with_a_domain_exception(): void
    {
        // Missing options must raise InvalidAlgorithmOptionsException (422),
        // never a generic error (500).
        foreach ($this->implementing(EncryptionAlgorithm::class) as $id => $algorithm) {
            foreach (['encrypt', 'decrypt'] as $operation) {
                try {
                    $algorithm->{$operation}('ABCD', []);
                    $this->fail("\"{$id}\": {$operation}() without options should throw");
                } catch (InvalidAlgorithmOptionsException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_options_schema_is_a_closed_object_schema(): void
    {
        foreach ($this->algorithms() as $id => $algorithm) {
            $schema = $this->optionsSchemaOf($algorithm);

            $properties = $schema->properties;
            $required = $schema->required;

            $this->assertSame('object', $schema->type, "\"{$id}\": options schema must be of type object");
            $this->assertInstanceOf(\stdClass::class, $properties, "\"{$id}\": properties must be a JSON object");
            $this->assertIsList($required, "\"{$id}\": required must be a list");
            $this->assertFalse($schema->additionalProperties, "\"{$id}\": undeclared options must not be allowed");
            $this->assertObjectNotHasProperty('$schema', $schema, "\"{$id}\": \$schema would break draft-07 validators");

            foreach ($required as $name) {
                $this->assertIsString($name, "\"{$id}\": required entries must be option names");
                $this->assertObjectHasProperty($name, $properties, "\"{$id}\": required option \"{$name}\" is not declared");
            }

            foreach ((array) $properties as $name => $property) {
                $this->assertInstanceOf(\stdClass::class, $property, "\"{$id}\".{$name}: must be a schema object");
                $this->assertNotEmpty($property->title ?? null, "\"{$id}\".{$name}: missing title");
                $this->assertNotEmpty($property->description ?? null, "\"{$id}\".{$name}: missing description");
            }
        }
    }

    public function test_requires_key_reflects_whether_the_schema_has_required_options(): void
    {
        foreach ($this->algorithms() as $id => $algorithm) {
            $this->assertSame(
                $this->optionsSchemaOf($algorithm)->required !== [],
                $algorithm->describe()->requiresKey,
                "\"{$id}\": requiresKey disagrees with the options schema",
            );
        }
    }

    public function test_valid_fixture_options_satisfy_the_schema(): void
    {
        foreach ($this->implementing(EncryptionAlgorithm::class) as $id => $algorithm) {
            $options = self::encryptionFixtures()[$id]['options'] ?? $this->fail("Missing fixture for \"{$id}\"");

            $this->assertTrue(
                $this->schemaAccepts($algorithm, $options),
                "\"{$id}\": the schema rejects options the algorithm accepts: ".json_encode($options),
            );
        }
    }

    public function test_options_the_algorithm_rejects_are_rejected_by_the_schema(): void
    {
        // Ensures that validating with the schema on the frontend gives the
        // same verdict as the backend, for everything JSON Schema can express.
        foreach ($this->implementing(EncryptionAlgorithm::class) as $id => $algorithm) {
            $invalid = self::encryptionFixtures()[$id]['invalid'] ?? $this->fail("Missing fixture for \"{$id}\"");

            foreach ($invalid as $options) {
                $encoded = json_encode($options);

                try {
                    $algorithm->encrypt('ABCD', $options);
                    $this->fail("\"{$id}\": fixture lists options the algorithm accepts as invalid: {$encoded}");
                } catch (InvalidAlgorithmOptionsException) {
                    $this->assertFalse(
                        $this->schemaAccepts($algorithm, $options),
                        "\"{$id}\": the schema accepts options the algorithm rejects: {$encoded}",
                    );
                }
            }
        }
    }

    public function test_decode_reverses_encode_for_any_bytes(): void
    {
        $samples = [...self::TEXT_SAMPLES, "\x00\x01\xfe\xff", random_bytes(64)];

        foreach ($this->implementing(EncodingAlgorithm::class) as $id => $algorithm) {
            foreach ($samples as $data) {
                $this->assertSame(
                    $data,
                    $algorithm->decode($algorithm->encode($data)),
                    "\"{$id}\": decode(encode(x)) !== x for x = ".bin2hex($data),
                );
            }
        }
    }

    public function test_hash_is_deterministic_fixed_length_lowercase_hex(): void
    {
        foreach ($this->implementing(HashAlgorithm::class) as $id => $algorithm) {
            $digests = array_map(fn (string $input) => $algorithm->hash($input), self::TEXT_SAMPLES);

            $this->assertSame($digests[1], $algorithm->hash(self::TEXT_SAMPLES[1]), "\"{$id}\": not deterministic");
            $this->assertCount(count($digests), array_unique($digests), "\"{$id}\": different inputs collided");
            $this->assertCount(1, array_unique(array_map('strlen', $digests)), "\"{$id}\": digest length varies");

            foreach ($digests as $digest) {
                $this->assertMatchesRegularExpression('/\A[0-9a-f]+\z/', $digest, "\"{$id}\": digest is not lowercase hex");
            }
        }
    }

    /**
     * @return array<string, DescribesAlgorithm>
     */
    private function algorithms(): array
    {
        $registry = $this->app->make(Registry::class);
        $algorithms = [];

        foreach ($registry->all() as $metadata) {
            $algorithms[$metadata->id] = $registry->get($metadata->id);
        }

        $this->assertNotEmpty($algorithms, 'No algorithms are registered');

        return $algorithms;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return array<string, DescribesAlgorithm&T>
     */
    private function implementing(string $contract): array
    {
        $algorithms = array_filter(
            $this->algorithms(),
            static fn (DescribesAlgorithm $algorithm): bool => $algorithm instanceof $contract,
        );

        $this->assertNotEmpty($algorithms, "No algorithms implement {$contract}");

        return $algorithms;
    }

    /**
     * The schema exactly as the client receives it (after JSON serialization).
     */
    private function optionsSchemaOf(DescribesAlgorithm $algorithm): \stdClass
    {
        $metadata = json_decode(json_encode($algorithm->describe(), JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $metadata);

        $schema = $metadata->options;
        $this->assertInstanceOf(\stdClass::class, $schema);

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function schemaAccepts(DescribesAlgorithm $algorithm, array $options): bool
    {
        // (object): empty options must become {} in JSON, not [].
        $data = json_decode(json_encode((object) $options, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);

        return (new Validator)->validate($data, $this->optionsSchemaOf($algorithm))->isValid();
    }

    /**
     * @return list<class-string>
     */
    private function operationContractsOf(DescribesAlgorithm $algorithm): array
    {
        return array_values(array_filter(
            array_keys(self::OPERATION_CONTRACTS),
            fn (string $contract) => $algorithm instanceof $contract,
        ));
    }
}
