<?php

declare(strict_types=1);

namespace WordPress\CommandCodeAiProvider\Models;

use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleTextGenerationModel;
use WordPress\CommandCodeAiProvider\Provider\CommandCodeProvider;

/**
 * Class for a Command Code text generation model.
 *
 * Command Code exposes an OpenAI-compatible Chat Completions API, so the full
 * request/response handling is inherited from
 * {@see AbstractOpenAiCompatibleTextGenerationModel}. Only the request URL
 * construction is provider specific.
 *
 * @since 0.1.0
 */
class CommandCodeTextGenerationModel extends AbstractOpenAiCompatibleTextGenerationModel
{
    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected function createRequest(
        HttpMethodEnum $method,
        string $path,
        array $headers = [],
        $data = null
    ): Request {
        // Chat completions can easily exceed WordPress's default 5-second
        // HTTP timeout, especially for vision requests. Without this, a
        // valid, working request routinely fails as a NetworkException.
        $options = new RequestOptions();
        $options->setTimeout(30.0);

        return new Request(
            $method,
            CommandCodeProvider::url($path),
            $headers,
            $data,
            $options
        );
    }

    /**
     * {@inheritDoc}
     *
     * The parent class sends the bare schema as `json_schema`, but the Chat
     * Completions format expects it nested under `schema` with a `name`.
     * Without the wrapper, structured output requests fail with HTTP 400.
     *
     * @since 0.1.2
     *
     * @param array<string, mixed>|null $outputSchema The output schema, if any.
     * @return array<string, mixed> The `response_format` parameter.
     */
    protected function prepareResponseFormatParam(?array $outputSchema): array
    {
        if (null === $outputSchema) {
            return ['type' => 'json_object'];
        }

        return [
            'type'        => 'json_schema',
            'json_schema' => [
                'name'   => 'response',
                'schema' => $outputSchema,
            ],
        ];
    }
}
