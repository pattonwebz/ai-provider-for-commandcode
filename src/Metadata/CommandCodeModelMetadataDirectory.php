<?php

declare(strict_types=1);

namespace WordPress\CommandCodeAiProvider\Metadata;

use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleModelMetadataDirectory;
use WordPress\CommandCodeAiProvider\Provider\CommandCodeProvider;

/**
 * Class for the Command Code model metadata directory.
 *
 * Model metadata is fetched live from Command Code's `GET /provider/v1/models`
 * endpoint and classified into capabilities and supported options. The Command
 * Code API does not return capability information, so the classification is
 * hardcoded here. Every rule in this file was verified against the live API on
 * 2026-09-08:
 *
 * - All models except the `claude-*` family are served via the OpenAI-compatible
 *   Chat Completions wire (`/provider/v1/chat/completions`). `claude-*` models
 *   require the Anthropic Messages wire and are therefore excluded.
 * - `temperature`/`top_p` were accepted by every tested family (including the
 *   GPT-5.x and Gemini lines, which reject them on their native APIs).
 * - `presence_penalty`/`frequency_penalty` were rejected only by the Google
 *   Gemini family.
 * - Vision (image input) support varies per model and is whitelisted in
 *   {@see self::isVisionCapable()}. Note: "vision" here means the model
 *   *describes* an image (image in, text out) — Command Code offers no
 *   image-generation models.
 *
 * @since 0.1.0
 *
 * @phpstan-type ModelsResponseData array{
 *     data: list<array{
 *         id: string,
 *         object?: string,
 *         created?: int,
 *         owned_by?: string,
 *         name?: string,
 *         context_length?: int
 *     }>
 * }
 */
class CommandCodeModelMetadataDirectory extends AbstractOpenAiCompatibleModelMetadataDirectory
{
    /**
     * Timeout (in seconds) for model catalog and availability requests.
     *
     * Command Code's `GET /provider/v1/models` endpoint consistently responds
     * in ~5.1 seconds — just past WordPress's 5 second default HTTP timeout —
     * which made every availability check fail with cURL error 28 and caused
     * connector key validation to report a false "invalid key" (core swallows
     * the exception and reverts the saved key). Requests to this endpoint
     * therefore override the default timeout.
     *
     * @since 0.1.1
     *
     * @var float
     */
    private const MODELS_REQUEST_TIMEOUT_SECONDS = 15.0;

    /**
     * Regular expression matching model IDs served on the Anthropic Messages
     * wire (`/provider/v1/messages`), which this provider does not implement.
     *
     * Verified 2026-09-08: sending a `claude-*` model to
     * `/provider/v1/chat/completions` returns HTTP 400 `unsupported_model`.
     *
     * @since 0.1.0
     *
     * @var string
     */
    private const ANTHROPIC_WIRE_MODEL_ID_PATTERN = '/^claude-/';

    /**
     * Regular expressions matching model IDs that are listed by the models
     * endpoint but are not callable on the Chat Completions wire.
     *
     * Verified 2026-09-08: `gpt-6-astra` returns HTTP 400 "not available on
     * this endpoint yet" on `/provider/v1/chat/completions`. Remove an entry
     * here once Command Code enables the model on the chat wire.
     *
     * @since 0.1.0
     *
     * @var list<string>
     */
    private const UNSUPPORTED_CHAT_WIRE_MODEL_ID_PATTERNS = [
        '/^gpt-6-astra$/',
    ];

    /**
     * Model IDs verified (2026-12-10) to read an image sent on the Chat
     * Completions wire: each was asked for a random number shown only in the
     * image. These advertise the `[text, image]` input modality combination.
     *
     * Exact IDs, not patterns, because support differs between variants of a
     * family. Anything not listed is treated as text-only, since
     * under-advertising is safe and over-advertising causes API errors.
     * Models that could not be tested (not in the testing plan, or unavailable)
     * are left out.
     *
     * @since 0.1.0
     *
     * @var list<string>
     */
    private const VISION_MODEL_IDS = [
        'gpt-6.2-sol',
        'gpt-6.1-terra',
        'gpt-6-sol',
        'gpt-6-luna',
        'gpt-5.6-sol',
        'gpt-5.6-terra',
        'gpt-5.6-luna',
        'gpt-5.5',
        'gpt-5.4',
        'gpt-5.4-mini',
        'gpt-5.3-codex',
        'deepseek/deepseek-v4-flash',
        'deepseek/deepseek-v4-flash-vision-exp',
        'deepseek/deepseek-v4.1-flash',
        'deepseek/deepseek-v4.1-flash-fast',
        'deepseek/deepseek-v4.1-flash-ultrafast',
        'moonshotai/Kimi-K3.1-Pro',
        'moonshotai/Kimi-K3',
        'moonshotai/Kimi-K2.7-Code',
        'moonshotai/Kimi-K2.7-Code-Highspeed',
        'moonshotai/Kimi-K2.6',
        'moonshotai/Kimi-K2.5',
        'z-ai/glm-5.3-flash',
        'z-ai/glm-5.3-flashx',
        'zai-org/GLM-5.4',
        'minimax/minimax-m4',
        'minimax/minimax-m3.1-flash',
        'MiniMaxAI/MiniMax-M3',
        'xiaomi/mimo-v2.6-pro',
        'xiaomi/mimo-v2.6-pro-ultraspeed',
        'xiaomi/mimo-v2.6-flash',
        'Qwen/Qwen4-Max',
        'Qwen/Qwen3.8-Omni-Flash',
        'Qwen/Qwen3.8-Max-Prime',
        'Qwen/Qwen3.8-Max-0902',
        'Qwen/Qwen3.8-Max',
        'Qwen/Qwen3.8-27B',
        'Qwen/Qwen3.8-Flash',
        'Qwen/Qwen3.7-Plus',
        'Qwen/Qwen3.7-Flash',
        'Qwen/Qwen3.6-Plus',
        'meituan/LongCat-2.0',
        'stepfun/Step-5',
        'stepfun/Step-3.7-Flash',
        'tencent/hy4',
        'tencent/hy4-flash',
        'tencent/hy4-preview',
        'google/gemini-4-carbon',
        'google/gemini-4-neon',
        'google/gemini-4-argon',
        'google/gemini-3.8-flash',
        'google/gemini-3.7-flash',
        'google/gemini-3.5-flash',
        'google/gemini-3.5-flash-lite',
        'google/gemini-3.1-flash-lite',
        'nvidia/nemotron-3.5-super-vl',
        'thinkingmachines/inkling-2-mini',
        'thinkingmachines/inkling-2-small',
        'stealth/crux-alpha:free',
        'meta/muse-spark-1.1',
        'meta/muse-spark-1.2',
        'meta/muse-spark-1.2-contributor',
        'meta/muse-spark-1.3',
        'meta/muse-spark-1.3-contributor',
        'meta/muse-spark-open',
        'meta/muse-ember',
        'meta/muse-ember-1.1',
        'meta/muse-ember-1.1:free',
        'xai/grok-4.5',
        'xai/grok-4.6',
        'xai/grok-4.7',
        'mistral/mistral-large-4',
        'subquadratic/subq-savant-1.4',
        'subquadratic/subq-savant-1.4:free',
    ];

    /**
     * Regular expressions matching model IDs that accept
     * `presence_penalty`/`frequency_penalty`. Verified 2026-09-08: the Google
     * Gemini family is the only tested family that rejects them (HTTP 400).
     *
     * @since 0.1.0
     *
     * @var list<string>
     */
    private const PENALTY_SUPPORTING_MODEL_ID_PATTERNS = [
        '/^(?!google\/).*$/',
    ];

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected function createRequest(HttpMethodEnum $method, string $path, array $headers = [], $data = null): Request
    {
        $options = new RequestOptions();
        $options->setTimeout(self::MODELS_REQUEST_TIMEOUT_SECONDS);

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
     * @since 0.1.0
     */
    protected function parseResponseToModelMetadataList(Response $response): array
    {
        /** @var ModelsResponseData $responseData */
        $responseData = $response->getData();
        if (!isset($responseData['data']) || !$responseData['data']) {
            throw ResponseException::fromMissingData('Command Code', 'data');
        }

        $textCapabilities = [
            CapabilityEnum::textGeneration(),
            CapabilityEnum::chatHistory(),
        ];
        $baseOptions = [
            new SupportedOption(OptionEnum::systemInstruction()),
            new SupportedOption(OptionEnum::candidateCount()),
            new SupportedOption(OptionEnum::maxTokens()),
            new SupportedOption(OptionEnum::stopSequences()),
            new SupportedOption(OptionEnum::temperature()),
            new SupportedOption(OptionEnum::topP()),
            new SupportedOption(OptionEnum::outputMimeType(), ['text/plain', 'application/json']),
            new SupportedOption(OptionEnum::outputSchema()),
            new SupportedOption(OptionEnum::functionDeclarations()),
            new SupportedOption(OptionEnum::customOptions()),
        ];
        $penaltyOptions = [
            new SupportedOption(OptionEnum::presencePenalty()),
            new SupportedOption(OptionEnum::frequencyPenalty()),
        ];

        $modelsData = (array) $responseData['data'];

        $models = array_values(
            array_map(
                static function (array $modelData) use (
                    $textCapabilities,
                    $baseOptions,
                    $penaltyOptions
                ): ?ModelMetadata {
                    if (!isset($modelData['id']) || !is_string($modelData['id'])) {
                        return null;
                    }
                    $modelId = $modelData['id'];

                    if (self::isExcludedModel($modelId)) {
                        return null;
                    }

                    // The API provides a display name when available.
                    $hasDisplayName = isset($modelData['name'])
                        && is_string($modelData['name'])
                        && '' !== $modelData['name'];
                    $displayName = $hasDisplayName ? $modelData['name'] : $modelId;

                    $modelOptions = $baseOptions;

                    // Penalties are only advertised for families verified to accept them.
                    if (self::supportsPenalties($modelId)) {
                        $modelOptions = array_merge($modelOptions, $penaltyOptions);
                    }

                    // Input modalities: text-only by default, image input for verified vision models.
                    $inputModalities = [[ModalityEnum::text()]];
                    if (self::isVisionCapable($modelId)) {
                        $inputModalities[] = [ModalityEnum::text(), ModalityEnum::image()];
                    }
                    $modelOptions[] = new SupportedOption(OptionEnum::inputModalities(), $inputModalities);
                    $modelOptions[] = new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]);

                    return new ModelMetadata(
                        $modelId,
                        $displayName,
                        $textCapabilities,
                        $modelOptions
                    );
                },
                $modelsData
            )
        );

        // Remove entries skipped by the classifier (excluded models).
        $models = array_values(array_filter($models));

        usort($models, [$this, 'modelSortCallback']);

        return $this->applyModelFilters($models);
    }

    /**
     * Applies the `ai_provider_for_commandcode_models` filter to the model list.
     *
     * Sites can use this filter to restrict the catalog to preferred models
     * (e.g. an allowlist of models they want to expose or pay for). The filter
     * must return a list of {@see ModelMetadata} instances. Filtering here
     * affects everything that reads the provider's catalog: automatic model
     * selection, model pickers in consuming plugins, and model preferences.
     *
     * Usage example — allowlist:
     *
     *     add_filter( 'ai_provider_for_commandcode_models', static function ( array $models ): array {
     *         $allowed = array( 'deepseek/deepseek-v4-flash', 'MiniMaxAI/MiniMax-M3' );
     *         return array_values( array_filter(
     *             $models,
     *             static function ( ModelMetadata $model ) use ( $allowed ): bool {
     *                 return in_array( $model->getId(), $allowed, true );
     *             }
     *         ) );
     *     } );
     *
     * @since 0.1.1
     *
     * @param list<ModelMetadata> $models The sorted model metadata list.
     * @return list<ModelMetadata> The filtered model metadata list.
     */
    protected function applyModelFilters(array $models): array
    {
        if (!function_exists('apply_filters')) {
            return $models;
        }

        $filtered = apply_filters('ai_provider_for_commandcode_models', $models);
        if (!is_array($filtered)) {
            return $models;
        }

        return array_values(array_filter(
            $filtered,
            static function ($model): bool {
                return $model instanceof ModelMetadata;
            }
        ));
    }

    /**
     * Checks whether a model ID is served by this provider at all.
     *
     * @since 0.1.0
     *
     * @param string $modelId The model ID.
     * @return bool True if the model should be excluded from the catalog.
     */
    private static function isExcludedModel(string $modelId): bool
    {
        if (preg_match(self::ANTHROPIC_WIRE_MODEL_ID_PATTERN, $modelId)) {
            return true;
        }

        foreach (self::UNSUPPORTED_CHAT_WIRE_MODEL_ID_PATTERNS as $pattern) {
            if (preg_match($pattern, $modelId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether a model supports image input (vision).
     *
     * Vision means the model accepts an image in the prompt and returns a text
     * description or analysis. It does not mean image generation, which the
     * Command Code API does not offer.
     *
     * @since 0.1.0
     *
     * @param string $modelId The model ID.
     * @return bool True if the model is verified vision-capable, false otherwise.
     */
    private static function isVisionCapable(string $modelId): bool
    {
        return in_array($modelId, self::VISION_MODEL_IDS, true);
    }

    /**
     * Checks whether a model accepts `presence_penalty` and `frequency_penalty`.
     *
     * @since 0.1.0
     *
     * @param string $modelId The model ID.
     * @return bool True if the model supports the penalty options.
     */
    private static function supportsPenalties(string $modelId): bool
    {
        foreach (self::PENALTY_SUPPORTING_MODEL_ID_PATTERNS as $pattern) {
            if (preg_match($pattern, $modelId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Callback function for sorting models by ID, to be used with `usort()`.
     *
     * The ordering intentionally drives the AI Client's automatic model
     * selection defaults: `deepseek/deepseek-v4-flash` (Command Code's default
     * model) is pinned first and reads images too, so it is the default for
     * both text and vision requests. `MiniMaxAI/MiniMax-M3` is pinned second
     * and becomes the vision default if the first model is filtered out.
     *
     * @since 0.1.0
     *
     * @param ModelMetadata $a First model.
     * @param ModelMetadata $b Second model.
     * @return int Comparison result.
     */
    protected function modelSortCallback(ModelMetadata $a, ModelMetadata $b): int
    {
        $aId = $a->getId();
        $bId = $b->getId();

        $aRank = self::modelRank($aId);
        $bRank = self::modelRank($bId);
        if ($aRank !== $bRank) {
            return $aRank <=> $bRank;
        }

        // Prefer non-preview models over preview models.
        if (false !== strpos($aId, '-preview') && false === strpos($bId, '-preview')) {
            return 1;
        }
        if (false !== strpos($bId, '-preview') && false === strpos($aId, '-preview')) {
            return -1;
        }

        return strcmp($aId, $bId);
    }

    /**
     * Returns the sort rank for a model ID.
     *
     * @since 0.1.0
     *
     * @param string $modelId The model ID.
     * @return int The sort rank (lower sorts first).
     */
    private static function modelRank(string $modelId): int
    {
        if ('deepseek/deepseek-v4-flash' === $modelId) {
            return 0;
        }
        if ('MiniMaxAI/MiniMax-M3' === $modelId) {
            return 1;
        }
        return 2;
    }
}
