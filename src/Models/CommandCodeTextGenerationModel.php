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
 * {@see AbstractOpenAiCompatibleTextGenerationModel}.
 *
 * Provider-specific behaviour added here:
 * - request URLs point at Command Code's provider base URL, with a longer
 *   HTTP timeout than WordPress's 5-second default;
 * - every Chat Completions request carries a `CommandCode-Session-Id` header,
 *   which is required by the Command Code API (HTTP 400 `session_id_required`
 *   without it). The value must stay the same for all requests in a
 *   conversation and change for the next conversation.
 *
 * @since 0.1.0
 */
class CommandCodeTextGenerationModel extends AbstractOpenAiCompatibleTextGenerationModel
{
    /**
     * Request header carrying the conversation session identifier.
     *
     * @since 0.1.4
     */
    public const SESSION_ID_HEADER = 'CommandCode-Session-Id';

    /**
     * Filter hook for overriding the automatically derived session ID.
     *
     * @since 0.1.4
     */
    public const SESSION_ID_FILTER = 'ai_provider_for_commandcode_session_id';

    /**
     * Maximum accepted length of a session ID (per Command Code API docs).
     *
     * @since 0.1.4
     */
    private const SESSION_ID_MAX_LENGTH = 256;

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
        $sessionId = $this->getSessionId($data);
        if ($sessionId !== null && !$this->hasHeader($headers, self::SESSION_ID_HEADER)) {
            $headers[self::SESSION_ID_HEADER] = $sessionId;
        }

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

    /**
     * Returns the session ID to send with a request.
     *
     * The value is derived from the conversation itself — the first
     * non-system message in the request payload — so that every request in the
     * same conversation (with the same opening message) gets the same header
     * value, while a conversation starting with a different message gets a
     * different one. The plugin has no other conversation identifier available:
     * the WordPress AI Client is stateless and passes the full message list on
     * every request.
     *
     * Sites that keep their own conversation identifier can supply it via the
     * {@see self::SESSION_ID_FILTER} filter. The filtered value must be a
     * printable ASCII string of at most 256 characters, otherwise it is ignored.
     *
     * @since 0.1.4
     *
     * @param mixed $data Request payload data (expected to be an array with a `messages` key).
     * @return string|null Session ID, or null when no valid value can be produced.
     */
    protected function getSessionId($data): ?string
    {
        $messages = array();
        if (is_array($data) && isset($data['messages']) && is_array($data['messages'])) {
            $messages = $data['messages'];
        }

        $sessionId = $this->deriveSessionId($messages);

        if (function_exists('apply_filters')) {
            $filtered = apply_filters(self::SESSION_ID_FILTER, $sessionId, $messages);
            if (is_string($filtered) && self::isValidSessionId($filtered)) {
                return $filtered;
            }
        }

        return self::isValidSessionId($sessionId) ? $sessionId : null;
    }

    /**
     * Derives a stable UUID-shaped session ID from the conversation messages.
     *
     * The first non-system message is the conversation anchor: it is unchanged
     * as the conversation grows, so the derived value is stable for the whole
     * conversation. Note that two separate conversations whose first user
     * message is identical will derive the same value — use
     * {@see self::SESSION_ID_FILTER} to supply a stronger identifier when that
     * matters.
     *
     * @since 0.1.4
     *
     * @param array<mixed> $messages Prepared message list for the API request.
     * @return string UUID-shaped deterministic session ID.
     */
    protected function deriveSessionId(array $messages): string
    {
        $anchor = array();
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $role = isset($message['role']) && is_string($message['role']) ? $message['role'] : '';
            if ($role === 'system' || $role === 'developer') {
                continue;
            }
            $anchor = $message;
            break;
        }

        if ($anchor === array()) {
            $anchor = array('role' => '', 'content' => '');
        }

        $encoded = json_encode($anchor);
        if (!is_string($encoded)) {
            $encoded = '';
        }

        $hex = substr(hash('sha256', $encoded), 0, 32);
        $variant = ((int) hexdec($hex[16]) & 0x3) | 0x8;

        return sprintf(
            '%s-%s-5%s-%x%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            $variant,
            substr($hex, 17, 3),
            substr($hex, 20, 12)
        );
    }

    /**
     * Checks whether a value is acceptable as a Command Code session ID.
     *
     * @since 0.1.4
     *
     * @param mixed $value Candidate session ID.
     * @return bool True when the value is a non-empty printable ASCII string of at most 256 characters.
     */
    protected static function isValidSessionId($value): bool
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= self::SESSION_ID_MAX_LENGTH
            && preg_match('/^[\x20-\x7E]+$/', $value) === 1;
    }

    /**
     * Checks whether the headers array already contains a header (case-insensitive).
     *
     * @since 0.1.4
     *
     * @param array<string, mixed> $headers Header map.
     * @param string               $name    Header name to look for.
     * @return bool True when present.
     */
    private function hasHeader(array $headers, string $name): bool
    {
        foreach ($headers as $headerName => $value) {
            if (strcasecmp((string) $headerName, $name) === 0) {
                return true;
            }
        }
        return false;
    }
}
