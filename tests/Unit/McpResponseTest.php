<?php

declare(strict_types=1);

namespace Gemvc\Response\Mcp\Tests\Unit;

use Gemvc\Response\Contracts\DocumentableResponseInterface;
use Gemvc\Response\Contracts\ResponseDocSpec;
use Gemvc\Response\Contracts\ResponseInterface;
use Gemvc\Response\Mcp\McpContent;
use Gemvc\Response\Mcp\McpResponse;
use PHPUnit\Framework\TestCase;

final class McpResponseTest extends TestCase
{
    public function testInitializeHandshakeEncodesCapabilitiesAndProtocolHeader(): void
    {
        $response = McpResponse::initialize(
            id: 1,
            serverName: 'gemvc-mcp',
            serverVersion: '1.0.0',
            capabilities: ['tools' => [], 'resources' => ['subscribe' => true]],
            instructions: 'Use tools to query the catalog.',
        )->withSessionId('sess-abc-123');

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertInstanceOf(DocumentableResponseInterface::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getContentType());
        $this->assertSame('sess-abc-123', $response->getHeaders()['Mcp-Session-Id'] ?? null);
        $this->assertSame(McpResponse::DEFAULT_PROTOCOL_VERSION, $response->getHeaders()['MCP-Protocol-Version'] ?? null);

        $json = $response->toJson();
        $this->assertStringContainsString('"tools":{}', $json);
        $this->assertStringContainsString('"subscribe":true', $json);
        $this->assertStringContainsString('"name":"gemvc-mcp"', $json);
        $this->assertStringContainsString('"instructions":"Use tools to query the catalog."', $json);
    }

    public function testPongEncodesEmptyJsonObject(): void
    {
        $response = McpResponse::pong('req-42');
        $this->assertSame('{"jsonrpc":"2.0","id":"req-42","result":{}}', $response->toJson());
    }

    public function testToolsListAndToolResultWithStructuredContent(): void
    {
        $list = McpResponse::toolsList(2, [
            [
                'name' => 'get_weather',
                'description' => 'Get current weather',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['city' => ['type' => 'string']],
                    'required' => ['city'],
                ],
            ],
        ], 'cursor-next');

        $decodedList = json_decode($list->toJson(), true);
        $this->assertIsArray($decodedList);
        $this->assertSame('2.0', $decodedList['jsonrpc']);
        $this->assertSame(2, $decodedList['id']);
        $this->assertIsArray($decodedList['result']);
        $this->assertSame('cursor-next', $decodedList['result']['nextCursor']);

        $call = McpResponse::toolText(3, 'Berlin: 18°C', false, ['city' => 'Berlin', 'tempC' => 18]);
        $decodedCall = json_decode($call->toJson(), true);
        $this->assertIsArray($decodedCall);
        $this->assertIsArray($decodedCall['result']);
        $this->assertFalse($decodedCall['result']['isError']);
        $this->assertSame(['city' => 'Berlin', 'tempC' => 18], $decodedCall['result']['structuredContent']);

        $toolErr = McpResponse::toolError(4, 'City not found');
        $decodedErr = json_decode($toolErr->toJson(), true);
        $this->assertIsArray($decodedErr);
        $this->assertIsArray($decodedErr['result']);
        $this->assertTrue($decodedErr['result']['isError']);
    }

    public function testResourcesPromptsAndContentBlocks(): void
    {
        $resList = McpResponse::resourcesList(5, [
            ['uri' => 'gemvc://docs/openapi', 'name' => 'OpenAPI Spec', 'mimeType' => 'application/json'],
        ]);
        $this->assertStringContainsString('gemvc://docs/openapi', $resList->toJson());

        $resRead = McpResponse::resourceText(6, 'gemvc://docs/readme', '# Hello', 'text/markdown');
        $this->assertStringContainsString('"mimeType":"text/markdown"', $resRead->toJson());

        $promptsList = McpResponse::promptsList(7, [['name' => 'summarize', 'description' => 'Summarize text']]);
        $this->assertStringContainsString('"name":"summarize"', $promptsList->toJson());

        $promptGet = McpResponse::promptGet(8, [
            ['role' => 'user', 'content' => McpContent::text('Summarize this.')],
        ], 'Summary prompt');
        $this->assertStringContainsString('"description":"Summary prompt"', $promptGet->toJson());

        $img = McpContent::image('aGVsbG8=', 'image/png', ['priority' => 0.8]);
        $this->assertSame('image', $img['type']);
        $this->assertSame(['priority' => 0.8], $img['annotations']);

        $audio = McpContent::audio('YXVkaW8=', 'audio/wav');
        $this->assertSame('audio', $audio['type']);

        $link = McpContent::resourceLink('gemvc://logs/1', 'Log 1', 'Latest log', 'text/plain');
        $this->assertSame('resource_link', $link['type']);

        $blob = McpContent::resourceBlob('gemvc://bin/1', 'AQID', 'application/octet-stream');
        $this->assertSame('resource', $blob['type']);
    }

    public function testJsonRpcErrorFactoriesAndAccepted(): void
    {
        $parseErr = McpResponse::parseError();
        $this->assertSame(400, $parseErr->getStatusCode());
        $this->assertStringContainsString('-32700', $parseErr->toJson());

        $invalidReq = McpResponse::invalidRequest(null, 'Missing jsonrpc');
        $this->assertSame(400, $invalidReq->getStatusCode());
        $this->assertStringContainsString('-32600', $invalidReq->toJson());

        $notFound = McpResponse::methodNotFound(9, 'unknown/method');
        $this->assertSame(200, $notFound->getStatusCode());
        $this->assertStringContainsString('-32601', $notFound->toJson());
        $this->assertStringContainsString('unknown/method', $notFound->toJson());

        $invalidParams = McpResponse::invalidParams(10, 'city is required', ['field' => 'city']);
        $this->assertStringContainsString('-32602', $invalidParams->toJson());

        $internal = McpResponse::internalError(11, 'DB unavailable');
        $this->assertStringContainsString('-32603', $internal->toJson());

        $resNotFound = McpResponse::resourceNotFound(12, 'gemvc://missing');
        $this->assertStringContainsString('-32002', $resNotFound->toJson());

        $accepted = McpResponse::accepted()->withSessionId("sess\r\n-injected");
        $this->assertSame(202, $accepted->getStatusCode());
        $this->assertSame('', $accepted->toJson());
        $this->assertSame('sess-injected', $accepted->getHeaders()['Mcp-Session-Id'] ?? null);
    }

    public function testStreamableHttpSseInSwooleAndSapi(): void
    {
        $generator = static function (): \Generator {
            yield 'evt-1' => McpResponse::progressNotification('tok-1', 50, 100, 'Halfway');
            yield 'evt-2' => McpResponse::toolText(15, 'Finished');
        };

        $response = McpResponse::stream($generator())->withSessionId('sess-stream');
        $this->assertTrue($response->isStreaming());
        $this->assertSame('text/event-stream; charset=utf-8', $response->getContentType());
        $this->assertSame('no-cache, no-transform', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame('no', $response->getHeaders()['X-Accel-Buffering'] ?? null);

        $swoole = new class {
            /** @var array<string, string> */
            public array $headers = [];
            public int $statusCode = 0;
            /** @var list<string> */
            public array $writes = [];
            public bool $ended = false;

            public function header(string $name, string $value): void
            {
                $this->headers[$name] = $value;
            }

            public function status(int $code): void
            {
                $this->statusCode = $code;
            }

            public function write(string $chunk): void
            {
                $this->writes[] = $chunk;
            }

            public function end(string $data = ''): void
            {
                if ($data !== '') {
                    $this->writes[] = $data;
                }
                $this->ended = true;
            }
        };

        $response->showSwoole($swoole);

        $this->assertSame(200, $swoole->statusCode);
        $this->assertTrue($swoole->ended);
        $this->assertCount(2, $swoole->writes);
        $this->assertStringContainsString("id: evt-1\nevent: message\ndata: ", $swoole->writes[0]);
        $this->assertStringContainsString('notifications/progress', $swoole->writes[0]);
        $this->assertStringContainsString("id: evt-2\nevent: message\ndata: ", $swoole->writes[1]);
        $this->assertStringContainsString('"text":"Finished"', $swoole->writes[1]);
    }

    public function testShowSwooleForStandardJsonResponse(): void
    {
        $response = McpResponse::toolText(99, 'OK')->withStatus(200)->withHeader('X-Test', '1');
        $swoole = new class {
            /** @var array<string, string> */
            public array $headers = [];
            public int $statusCode = 0;
            public string $body = '';

            public function header(string $name, string $value): void
            {
                $this->headers[$name] = $value;
            }

            public function status(int $code): void
            {
                $this->statusCode = $code;
            }

            public function end(string $data = ''): void
            {
                $this->body = $data;
            }
        };

        $response->showSwoole($swoole);

        $this->assertSame(200, $swoole->statusCode);
        $this->assertSame('1', $swoole->headers['X-Test'] ?? null);
        $this->assertStringContainsString('"id":99', $swoole->body);
    }

    public function testDocumentExampleReturnsValidDocSpec(): void
    {
        $spec = McpResponse::documentExample(null);
        $this->assertSame('application/json; charset=utf-8', $spec->mediaType);
        $this->assertSame(ResponseDocSpec::SYNTAX_JSON, $spec->syntaxHint);
        $this->assertSame(200, $spec->statusCode);
        $this->assertFalse($spec->isStreaming);
        $this->assertFalse($spec->isBinary);
        $this->assertStringContainsString('"jsonrpc": "2.0"', $spec->exampleBody);
    }
}
