<?php

declare(strict_types=1);

namespace WordPress\CommandCodeAiProvider\Tests\unit\Models;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use WordPress\CommandCodeAiProvider\Models\CommandCodeTextGenerationModel;

/**
 * @covers \WordPress\CommandCodeAiProvider\Models\CommandCodeTextGenerationModel
 */
class CommandCodeTextGenerationModelTest extends TestCase
{
    public function testResponseFormatWrapsSchemaWithName(): void
    {
        $schema = [
            'type'       => 'object',
            'properties' => ['value' => ['type' => 'string']],
        ];

        $this->assertSame(
            [
                'type'        => 'json_schema',
                'json_schema' => [
                    'name'   => 'response',
                    'schema' => $schema,
                ],
            ],
            $this->prepareResponseFormat($schema)
        );
    }

    public function testResponseFormatWithoutSchemaAsksForJsonObject(): void
    {
        $this->assertSame(['type' => 'json_object'], $this->prepareResponseFormat(null));
    }

    /**
     * Calls the protected method, which does not depend on constructor state.
     *
     * @param array<string, mixed>|null $schema The output schema.
     * @return array<string, mixed>
     */
    private function prepareResponseFormat(?array $schema): array
    {
        $method = new ReflectionMethod(CommandCodeTextGenerationModel::class, 'prepareResponseFormatParam');
        $method->setAccessible(true);
        $model = (new ReflectionClass(CommandCodeTextGenerationModel::class))->newInstanceWithoutConstructor();

        return $method->invoke($model, $schema);
    }
}
