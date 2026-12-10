<?php

namespace Tests\Unit\Sync;

use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Hashing\HashConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HashConfigTest extends TestCase
{
    public function test_valid_config_is_sorted(): void
    {
        $config = HashConfig::fromArray([
            'include_fields' => ['price', 'source_payload', 'name'],
            'ignore_fields' => ['source_payload.warehouse', 'source_payload.audit.at'],
        ]);

        $this->assertSame(['name', 'price', 'source_payload'], $config->includeFields);
        $this->assertSame(['source_payload.audit.at', 'source_payload.warehouse'], $config->ignoreFields);
        $this->assertSame([['audit', 'at'], ['warehouse']], $config->ignoredInside('source_payload'));
        $this->assertSame([], $config->ignoredInside('price'));
    }

    public function test_ignore_fields_is_optional(): void
    {
        $this->assertSame([], HashConfig::fromArray(['include_fields' => ['sku']])->ignoreFields);
    }

    public static function invalidConfigs(): array
    {
        return [
            'null' => [null, 'hash: must be an object'],
            'string' => ['name,price', 'hash: must be an object'],
            'list instead of object' => [['name', 'price'], 'hash: must be an object'],
            'empty object' => [[], 'hash.include_fields: is required'],
            'include missing' => [['ignore_fields' => []], 'hash.include_fields: is required'],
            'include empty' => [['include_fields' => []], 'hash.include_fields: must name at least one field'],
            'include not a list' => [['include_fields' => 'name'], 'hash.include_fields: must be a list'],
            'include as map' => [['include_fields' => ['a' => 'name']], 'hash.include_fields: must be a list'],
            'non-string entry' => [['include_fields' => [5]], 'hash.include_fields.0: int is not a valid field path'],
            'wildcard' => [['include_fields' => ['items.*']], 'hash.include_fields.0: "items.*" is not a valid field path'],
            'php code' => [['include_fields' => ['phpinfo()']], 'hash.include_fields.0: "phpinfo()" is not a valid field path'],
            'duplicate' => [['include_fields' => ['name', 'name']], 'hash.include_fields.1: "name" is listed twice'],
            'overlap' => [['include_fields' => ['source_payload', 'source_payload.weight_kg']], '"source_payload.weight_kg" is already covered by "source_payload"'],
            'unknown key' => [['include_fields' => ['name'], 'exclude' => ['x']], 'hash.exclude: unknown key'],
            'ignore not a list' => [['include_fields' => ['name'], 'ignore_fields' => 'x'], 'hash.ignore_fields: must be a list'],
            'ignore outside include' => [['include_fields' => ['name'], 'ignore_fields' => ['price']], 'hash.ignore_fields: "price" is not inside any included field'],
            'ignore equals include' => [['include_fields' => ['name'], 'ignore_fields' => ['name']], 'hash.ignore_fields: "name" is also in include_fields'],
            'too many' => [['include_fields' => array_map(fn ($i) => "f{$i}", range(1, 101))], 'at most 100 entries'],
        ];
    }

    #[DataProvider('invalidConfigs')]
    public function test_invalid_config_is_rejected(mixed $config, string $expectedError): void
    {
        try {
            HashConfig::fromArray($config);
            $this->fail('Expected InvalidSyncConfiguration');
        } catch (InvalidSyncConfiguration $e) {
            $this->assertStringContainsString($expectedError, implode("\n", $e->errors));
        }
    }

    public function test_all_errors_are_reported_together(): void
    {
        try {
            HashConfig::fromArray(['include_fields' => ['ok', 'bad path', 'ok'], 'ignore_fields' => ['nope'], 'extra' => 1]);
            $this->fail('Expected InvalidSyncConfiguration');
        } catch (InvalidSyncConfiguration $e) {
            $this->assertCount(4, $e->errors);
            $this->assertStringStartsWith('Invalid sync configuration: ', $e->getMessage());
        }
    }
}
