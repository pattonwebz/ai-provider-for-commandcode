<?php

declare(strict_types=1);

namespace WordPress\CommandCodeAiProvider\Tests\unit\Models;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\CommandCodeAiProvider\Models\CommandCodeTextGenerationModel;

/**
 * @covers \WordPress\CommandCodeAiProvider\Models\CommandCodeTextGenerationModel
 */
class CommandCodeTextGenerationModelTest extends TestCase
{
    /**
     * Tear down filters registered by a test.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        remove_all_filters(CommandCodeTextGenerationModel::SESSION_ID_FILTER);
        parent::tearDown();
    }

    /**
     * Sends a chat completions request through the model's request factory.
     *
     * @param array<string, mixed>  $payload Request payload data.
     * @param array<string, string> $headers Request headers.
     * @return Request The created request.
     */
    private function createChatRequest(array $payload, array $headers = array()): Request
    {
        $exposerClass = new class extends CommandCodeTextGenerationModel {
            /**
             * Skips the parent constructor: these tests only exercise createRequest().
             */
            public function __construct()
            {
            }

            /**
             * Exposes the protected request factory for testing.
             *
             * @param HttpMethodEnum        $method  HTTP method.
             * @param string                $path    Endpoint path.
             * @param array<string, string> $headers Request headers.
             * @param mixed                 $data    Request data.
             * @return Request
             */
            public function exposeCreateRequest(
                HttpMethodEnum $method,
                string $path,
                array $headers = [],
                $data = null
            ): Request {
                return $this->createRequest($method, $path, $headers, $data);
            }
        };

        return $exposerClass->exposeCreateRequest(
            HttpMethodEnum::POST(),
            'chat/completions',
            $headers,
            $payload
        );
    }

    /**
     * A normal chat request carries the session header with a UUID-shaped value.
     *
     * @return void
     */
    public function testChatRequestIncludesSessionIdHeader(): void
    {
        $request = $this->createChatRequest(array(
            'model' => 'deepseek/deepseek-v4-flash',
            'messages' => array(
                array('role' => 'user', 'content' => array(array('type' => 'text', 'text' => 'Hello there'))),
            ),
        ));

        $this->assertSame(
            'https://api.commandcode.ai/provider/v1/chat/completions',
            $request->getUri()
        );

        $value = $request->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER);
        $this->assertIsString($value);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $value
        );
    }

    /**
     * The same conversation growing over turns keeps one stable session ID.
     *
     * @return void
     */
    public function testSessionIdIsStableAsConversationGrows(): void
    {
        $firstUser = array('role' => 'user', 'content' => array(array('type' => 'text', 'text' => 'Start here')));
        $assistant = array('role' => 'assistant', 'content' => array(array('type' => 'text', 'text' => 'Sure.')));
        $secondUser = array('role' => 'user', 'content' => array(array('type' => 'text', 'text' => 'Follow up')));

        $first = $this->createChatRequest(array('messages' => array($firstUser)));
        $second = $this->createChatRequest(array('messages' => array($firstUser, $assistant, $secondUser)));

        $this->assertSame(
            $first->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER),
            $second->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER)
        );
    }

    /**
     * A conversation starting with a different message gets a different session ID.
     *
     * @return void
     */
    public function testSessionIdDiffersForNewConversation(): void
    {
        $first = $this->createChatRequest(array(
            'messages' => array(
                array('role' => 'user', 'content' => array(array('type' => 'text', 'text' => 'Conversation one'))),
            ),
        ));
        $second = $this->createChatRequest(array(
            'messages' => array(
                array('role' => 'user', 'content' => array(array('type' => 'text', 'text' => 'Conversation two'))),
            ),
        ));

        $this->assertNotSame(
            $first->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER),
            $second->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER)
        );
    }

    /**
     * A shared system instruction does not collapse distinct conversations onto one ID.
     *
     * @return void
     */
    public function testSystemMessageDoesNotDetermineSessionId(): void
    {
        $system = array('role' => 'system', 'content' => array(array('type' => 'text', 'text' => 'You are helpful.')));

        $first = $this->createChatRequest(array(
            'messages' => array(
                $system,
                array('role' => 'user', 'content' => array(array('type' => 'text', 'text' => 'First topic'))),
            ),
        ));
        $second = $this->createChatRequest(array(
            'messages' => array(
                $system,
                array('role' => 'user', 'content' => array(array('type' => 'text', 'text' => 'Second topic'))),
            ),
        ));

        $this->assertNotSame(
            $first->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER),
            $second->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER)
        );
    }

    /**
     * A caller-supplied header value is not overwritten.
     *
     * @return void
     */
    public function testExistingSessionHeaderIsPreserved(): void
    {
        $request = $this->createChatRequest(
            array('messages' => array(array('role' => 'user', 'content' => 'Hi'))),
            array(CommandCodeTextGenerationModel::SESSION_ID_HEADER => 'my-fixed-session')
        );

        $this->assertSame(
            'my-fixed-session',
            $request->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER)
        );
    }

    /**
     * The session header survives request authentication (which adds Authorization).
     *
     * @return void
     */
    public function testSessionHeaderSurvivesAuthentication(): void
    {
        $request = $this->createChatRequest(
            array('messages' => array(array('role' => 'user', 'content' => 'Hi'))),
            array('Content-Type' => 'application/json')
        );

        $authenticated = (new ApiKeyRequestAuthentication('cmd-test-key'))
            ->authenticateRequest($request);

        $this->assertSame('Bearer cmd-test-key', $authenticated->getHeaderAsString('Authorization'));
        $this->assertSame(
            $request->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER),
            $authenticated->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER)
        );
        $this->assertSame(
            'application/json',
            $authenticated->getHeaderAsString('Content-Type')
        );
    }

    /**
     * The filter can supply a site's own conversation identifier.
     *
     * @return void
     */
    public function testFilterCanOverrideSessionId(): void
    {
        $seenMessages = null;
        add_filter(
            CommandCodeTextGenerationModel::SESSION_ID_FILTER,
            static function (string $sessionId, array $messages) use (&$seenMessages): string {
                $seenMessages = $messages;
                return 'site-conversation-42';
            }
        );

        $messages = array(array('role' => 'user', 'content' => 'Hello'));
        $request = $this->createChatRequest(array('messages' => $messages));

        $this->assertSame(
            'site-conversation-42',
            $request->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER)
        );
        $this->assertSame($messages, $seenMessages);
    }

    /**
     * Invalid filtered values (non-ASCII, too long, empty) are ignored.
     *
     * @return void
     */
    public function testInvalidFilteredSessionIdIsIgnored(): void
    {
        $baseline = $this->createChatRequest(array(
            'messages' => array(array('role' => 'user', 'content' => 'Hello')),
        ))->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER);

        add_filter(
            CommandCodeTextGenerationModel::SESSION_ID_FILTER,
            static function (string $sessionId): string {
                return "bad\nvalue";
            }
        );

        $request = $this->createChatRequest(array(
            'messages' => array(array('role' => 'user', 'content' => 'Hello')),
        ));

        $this->assertSame(
            $baseline,
            $request->getHeaderAsString(CommandCodeTextGenerationModel::SESSION_ID_HEADER)
        );
    }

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
