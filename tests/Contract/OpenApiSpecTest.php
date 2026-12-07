<?php

namespace Tests\Contract;

use App\Cryptography\Contracts\DescribesAlgorithm;
use App\Cryptography\Contracts\EncryptionAlgorithm;
use App\Cryptography\Registry;
use Illuminate\Support\Facades\Route;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use stdClass;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Keeps openapi.yaml in step with the application:
 *
 * - it documents exactly the routes the application has;
 * - the algorithm ids, the options schemas and the input limit match the code;
 * - every example matches its own schema;
 * - every request example is sent to the API, and the response must have the
 *   status the example declares (x-status, 200 by default) and match the
 *   documented schema. When a response example has the same name as the
 *   request example ("default" for operations without a body), the response
 *   body must be exactly that example.
 */
final class OpenApiSpecTest extends TestCase
{
    private const SPEC_PATH = __DIR__.'/../../openapi.yaml';

    private const JSON_SCHEMA_DIALECT = 'https://json-schema.org/draft/2020-12/schema';

    private const HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /**
     * Schema of each encryption algorithm's options in the spec. A new
     * encryption algorithm needs an entry here and the schema in the spec.
     */
    private const OPTIONS_SCHEMAS = [
        'caesar' => 'CaesarOptions',
        'vigenere' => 'VigenereOptions',
        'hill' => 'HillOptions',
        'aes-256-gcm' => 'Aes256GcmOptions',
    ];

    private ?stdClass $spec = null;

    public function test_spec_is_openapi_3_1_with_the_api_version(): void
    {
        $version = $this->field($this->spec(), 'openapi');

        $this->assertIsString($version);
        $this->assertStringStartsWith('3.1.', $version);
        $this->assertSame(
            config()->string('app.version'),
            $this->field($this->object($this->field($this->spec(), 'info'), 'info'), 'version'),
        );
    }

    public function test_spec_documents_exactly_the_application_routes(): void
    {
        $application = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $application[] = $method.' '.($route->uri() === '/' ? '/' : '/'.$route->uri());
                }
            }
        }

        $documented = [];

        foreach ($this->operations() as [$method, $path]) {
            $documented[] = strtoupper($method).' '.$path;
        }

        sort($application);
        sort($documented);

        $this->assertSame($application, $documented);
    }

    public function test_algorithm_ids_are_the_registered_algorithms(): void
    {
        $registered = array_keys($this->algorithms());
        $documented = $this->field($this->schema('AlgorithmId'), 'enum');
        $this->assertIsArray($documented);

        sort($registered);
        sort($documented);

        $this->assertSame($registered, $documented);
    }

    public function test_options_schemas_are_the_ones_the_algorithms_declare(): void
    {
        $checked = 0;

        foreach ($this->algorithms() as $id => $algorithm) {
            if (! $algorithm instanceof EncryptionAlgorithm) {
                continue;
            }

            $this->assertArrayHasKey($id, self::OPTIONS_SCHEMAS, "Add \"{$id}\" to OPTIONS_SCHEMAS and its options schema to the spec.");

            $declared = json_decode((string) json_encode($algorithm->describe()->options));

            $this->assertEquals($declared, $this->schema(self::OPTIONS_SCHEMAS[$id]), "Options schema of \"{$id}\" differs from describe().");
            $checked++;
        }

        $this->assertSame(count(self::OPTIONS_SCHEMAS), $checked);
    }

    public function test_input_limit_is_the_configured_default(): void
    {
        foreach (['OperationRequest', 'InputRequest'] as $name) {
            $properties = $this->object($this->field($this->schema($name), 'properties'), "{$name}.properties");
            $input = $this->object($this->field($properties, 'input'), "{$name}.properties.input");

            $this->assertSame(
                config()->integer('app.api_max_input_length'),
                $this->field($input, 'maxLength'),
                "{$name}.input.maxLength",
            );
        }
    }

    public function test_examples_match_their_schemas(): void
    {
        $checked = 0;

        foreach ($this->operations() as [$method, $path, $operation]) {
            $context = "{$method} {$path}";
            $request = $this->requestContent($operation, $context);

            // Only examples meant to succeed must satisfy the request schema:
            // the others show how the API rejects invalid requests.
            foreach ($this->examples($request, "{$context} request") as $name => $example) {
                if ($this->expectedStatus($example) === 200) {
                    $this->assertMatchesSchema($this->field($example, 'value'), $this->contentSchema($request, $context), "{$context} request example \"{$name}\"");
                    $checked++;
                }
            }

            foreach ($this->responses($operation, $context) as $status => $response) {
                $content = $this->jsonContent($response, "{$context} {$status}");

                foreach ($this->examples($content, "{$context} {$status}") as $name => $example) {
                    $this->assertMatchesSchema($this->field($example, 'value'), $this->contentSchema($content, "{$context} {$status}"), "{$context} {$status} example \"{$name}\"");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_the_api_answers_every_request_example_as_documented(): void
    {
        $sent = 0;

        foreach ($this->operations() as [$method, $path, $operation]) {
            $request = $this->requestContent($operation, "{$method} {$path}");

            // Operations without a body are called once, as they are; their
            // response example named "default", if any, must match the body.
            $examples = $request === null
                ? ['default' => (object) ['value' => []]]
                : $this->examples($request, "{$method} {$path} request");

            foreach ($examples as $name => $example) {
                $context = "{$method} {$path} example \"{$name}\"";
                $body = json_decode((string) json_encode($this->field($example, 'value')), true);
                $this->assertIsArray($body, "{$context}: the request body must be a JSON object");
                $status = $this->expectedStatus($example);

                $response = $this->json(strtoupper($method), $path, $body);

                $this->assertSame($status, $response->getStatusCode(), "{$context}: {$response->getContent()}");

                $responses = $this->responses($operation, $context);
                $this->assertArrayHasKey($status, $responses, "{$context}: status {$status} is not documented");
                $content = $this->jsonContent($responses[$status], $context);

                if ($content !== null) {
                    $actual = json_decode((string) $response->getContent());
                    $this->assertMatchesSchema($actual, $this->contentSchema($content, $context), $context);

                    $documented = $this->examples($content, $context)[$name] ?? null;

                    if ($documented !== null) {
                        $this->assertEquals($this->field($documented, 'value'), $actual, "{$context}: the body differs from the response example");
                    }
                }

                $sent++;
            }
        }

        $this->assertGreaterThan(0, $sent);
    }

    /**
     * @return array<string, DescribesAlgorithm> registered algorithms, by id.
     */
    private function algorithms(): array
    {
        $registry = $this->app->make(Registry::class);
        $algorithms = [];

        foreach ($registry->all() as $metadata) {
            $algorithms[$metadata->id] = $registry->get($metadata->id);
        }

        return $algorithms;
    }

    private function spec(): stdClass
    {
        return $this->spec ??= $this->object(
            Yaml::parseFile(self::SPEC_PATH, Yaml::PARSE_OBJECT_FOR_MAP),
            'openapi.yaml',
        );
    }

    /**
     * @return list<array{string, string, stdClass}> method, path and operation object.
     */
    private function operations(): array
    {
        $operations = [];

        foreach ($this->properties($this->field($this->spec(), 'paths'), 'paths') as $path => $item) {
            $item = $this->object($item, "paths.{$path}");

            foreach (self::HTTP_METHODS as $method) {
                $operation = $this->field($item, $method);

                if ($operation !== null) {
                    $operations[] = [$method, $path, $this->object($operation, "{$method} {$path}")];
                }
            }
        }

        return $operations;
    }

    private function schema(string $name): stdClass
    {
        $schemas = $this->object($this->field($this->components(), 'schemas'), 'components.schemas');

        return $this->object($this->field($schemas, $name), "components.schemas.{$name}");
    }

    private function components(): stdClass
    {
        return $this->object($this->field($this->spec(), 'components'), 'components');
    }

    /**
     * The application/json content of the operation's request body, if any.
     */
    private function requestContent(stdClass $operation, string $context): ?stdClass
    {
        $body = $this->field($operation, 'requestBody');

        return $body === null ? null : $this->jsonContent($this->object($body, "{$context} requestBody"), "{$context} requestBody");
    }

    /**
     * @return array<int, stdClass> response objects by status, with "$ref"s resolved.
     */
    private function responses(stdClass $operation, string $context): array
    {
        $responses = [];

        foreach ($this->properties($this->field($operation, 'responses'), "{$context} responses") as $status => $response) {
            $responses[(int) $status] = $this->resolve($this->object($response, "{$context} {$status}"));
        }

        return $responses;
    }

    /**
     * The application/json media type object of a request body or response.
     */
    private function jsonContent(stdClass $owner, string $context): ?stdClass
    {
        $content = $this->field($owner, 'content');

        if ($content === null) {
            return null;
        }

        $json = $this->field($this->object($content, "{$context} content"), 'application/json');

        return $json === null ? null : $this->object($json, "{$context} application/json");
    }

    private function contentSchema(?stdClass $content, string $context): stdClass
    {
        $this->assertNotNull($content, "{$context}: no application/json content");

        return $this->object($this->field($content, 'schema'), "{$context} schema");
    }

    /**
     * @return array<string, stdClass> example objects by name.
     */
    private function examples(?stdClass $content, string $context): array
    {
        $examples = [];

        if ($content !== null) {
            foreach ($this->properties($this->field($content, 'examples') ?? new stdClass, "{$context} examples") as $name => $example) {
                $examples[$name] = $this->object($example, "{$context} example \"{$name}\"");
            }
        }

        return $examples;
    }

    private function expectedStatus(stdClass $example): int
    {
        $status = $this->field($example, 'x-status') ?? 200;
        $this->assertIsInt($status, 'x-status must be an integer');

        return $status;
    }

    /**
     * Follows a "$ref" to #/components/... (used for shared responses).
     */
    private function resolve(stdClass $object): stdClass
    {
        $reference = $this->field($object, '$ref');

        if ($reference === null) {
            return $object;
        }

        $this->assertIsString($reference);
        $this->assertStringStartsWith('#/', $reference);

        $target = $this->spec();

        foreach (explode('/', substr($reference, 2)) as $segment) {
            $target = $this->object($this->field($target, $segment), $reference);
        }

        return $target;
    }

    /**
     * @return array<string, mixed> the object's properties.
     */
    private function properties(mixed $node, string $context): array
    {
        $properties = [];

        foreach (get_object_vars($this->object($node, $context)) as $name => $value) {
            $properties[(string) $name] = $value;
        }

        return $properties;
    }

    private function field(stdClass $node, string $property): mixed
    {
        return property_exists($node, $property) ? $node->{$property} : null;
    }

    private function object(mixed $node, string $context): stdClass
    {
        $this->assertInstanceOf(stdClass::class, $node, "{$context} must be an object");

        return $node;
    }

    private function assertMatchesSchema(mixed $data, stdClass $schema, string $context): void
    {
        // The schema is wrapped in a document that carries the components, so
        // its "$ref"s to #/components/schemas/... resolve.
        $document = (object) [
            '$schema' => self::JSON_SCHEMA_DIALECT,
            'components' => $this->components(),
            'allOf' => [$schema],
        ];

        $error = (new Validator)->validate($data, $document)->error();

        $this->assertNull($error, $context.': '.json_encode($error === null ? [] : (new ErrorFormatter)->format($error)));
    }
}
