# gemvc/response-mcp

Model Context Protocol (**MCP**) **JSON-RPC 2.0** and **Streamable HTTP (SSE)** response package for the [GEMVC](https://gemvc.de) framework ecosystem, implementing [`gemvc/response-contracts`](https://github.com/gemvc/response-contracts).

## Features

- Implements `ResponseInterface` across **Apache**, **Nginx PHP-FPM**, **FrankenPHP**, and **OpenSwoole** (never calls `die()`/`exit()`).
- Implements `DocumentableResponseInterface` for automatic API documentation (`gemvc/documentation`).
- **Zero-dependency** (only `gemvc/response-contracts`).
- Full **MCP Streamable HTTP** support:
  - JSON-RPC 2.0 responses (`application/json; charset=utf-8`)
  - `HTTP 202 Accepted` for notifications & client responses (`McpResponse::accepted()`)
  - Streamable HTTP SSE (`text/event-stream; charset=utf-8`) with resumable event IDs (`McpResponse::stream()`)
  - Session & protocol headers: `withSessionId()` (`Mcp-Session-Id`) and `withProtocolVersion()` (`MCP-Protocol-Version`)
- First-class factories for MCP methods:
  - `initialize()`, `pong()`, `toolsList()`, `toolResult()`, `toolText()`, `toolError()`
  - `resourcesList()`, `resourceRead()`, `resourceText()`
  - `promptsList()`, `promptGet()`
  - `notification()`, `progressNotification()`
  - JSON-RPC 2.0 & MCP errors: `parseError()`, `invalidRequest()`, `methodNotFound()`, `invalidParams()`, `internalError()`, `resourceNotFound()`
- Rich content block helpers via `McpContent` (`text()`, `image()`, `audio()`, `resourceText()`, `resourceBlob()`, `resourceLink()`).

## Installation

```bash
composer require gemvc/response-mcp
```

## Usage

### Initialize & Tool Call

```php
use Gemvc\Response\Mcp\McpResponse;

public function mcp(): McpResponse
{
    $body = $this->request->post;
    $id = $body['id'] ?? null;
    $method = $body['method'] ?? '';

    return match ($method) {
        'initialize' => McpResponse::initialize(
            id: $id,
            serverName: 'my-gemvc-mcp',
            serverVersion: '1.0.0',
            capabilities: ['tools' => []],
        )->withSessionId(bin2hex(random_bytes(16))),

        'tools/list' => McpResponse::toolsList($id, [
            [
                'name' => 'search_products',
                'description' => 'Search products in catalog',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['query' => ['type' => 'string']],
                    'required' => ['query'],
                ],
            ],
        ]),

        'tools/call' => McpResponse::toolText(
            id: $id,
            text: 'Found 3 products',
            structuredContent: ['count' => 3],
        ),

        'notifications/initialized' => McpResponse::accepted(),
        'ping' => McpResponse::pong($id),
        default => McpResponse::methodNotFound($id, $method),
    };
}
```

### Streamable HTTP (SSE) with Progress Notifications

```php
use Gemvc\Response\Mcp\McpResponse;

public function longTool(): McpResponse
{
    $stream = static function (): \Generator {
        yield 'evt-1' => McpResponse::progressNotification('tok-1', 50, 100, 'Indexing...');
        yield 'evt-2' => McpResponse::toolText(1, 'Indexing complete!');
    };

    return McpResponse::stream($stream())
        ->withSessionId('sess-123');
}
```

## Quality

```bash
composer phpstan   # PHPStan Level 9
composer test      # PHPUnit
```

## License

MIT
