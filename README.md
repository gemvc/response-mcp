# gemvc/response-mcp

Model Context Protocol (**MCP**) **JSON-RPC 2.0** and **Streamable HTTP (SSE)** response package for the [GEMVC](https://gemvc.de) framework ecosystem, implementing [`gemvc/response-contracts`](https://github.com/gemvc/response-contracts).

Build production-ready MCP servers directly inside your GEMVC REST microservices — running identically on **Apache**, **Nginx (PHP-FPM)**, **FrankenPHP**, and **OpenSwoole**.

## Features

- Implements `ResponseInterface` across **Apache**, **Nginx PHP-FPM**, **FrankenPHP**, and **OpenSwoole** (never calls `die()`/`exit()`).
- Implements `DocumentableResponseInterface` for automatic API documentation (`gemvc/documentation`).
- **Zero external dependencies** (only `gemvc/response-contracts`).
- Full **MCP Streamable HTTP (2025-06-18)** support:
  - JSON-RPC 2.0 responses (`application/json; charset=utf-8`)
  - `HTTP 202 Accepted` for JSON-RPC notifications & client responses (`McpResponse::accepted()`)
  - Streamable HTTP SSE (`text/event-stream; charset=utf-8`) with resumable event IDs (`McpResponse::stream()`)
  - Session & protocol headers with header-injection protection: `withSessionId()` (`Mcp-Session-Id`) and `withProtocolVersion()` (`MCP-Protocol-Version`)
- First-class factories for all MCP methods & JSON-RPC 2.0 error codes.
- Rich multi-modal content block helpers via `McpContent`.

---

## Installation

```bash
composer require gemvc/response-mcp
```

---

## Implementation Guide for GEMVC Developers

In GEMVC, any method in an `ApiService` class can return `McpResponse` directly because `McpResponse` implements `Gemvc\Response\Contracts\ResponseInterface`. GEMVC's dispatcher automatically calls `show()` (Apache/Nginx/FrankenPHP) or `showSwoole()` (OpenSwoole).

### Step 1: Create an MCP Service (`app/api/Mcp.php`)

Create `app/api/Mcp.php` and expose a `POST /api/Mcp/handle` endpoint that dispatches incoming JSON-RPC 2.0 requests:

```php
<?php

declare(strict_types=1);

namespace App\Api;

use App\Controller\ProductController;
use Gemvc\Core\ApiService;
use Gemvc\Http\Request;
use Gemvc\Response\Mcp\McpContent;
use Gemvc\Response\Mcp\McpResponse;

class Mcp extends ApiService
{
    public function __construct(Request $request)
    {
        parent::__construct($request);
    }

    /**
     * MCP Streamable HTTP endpoint (JSON-RPC 2.0 + SSE).
     *
     * @http POST
     * @description Model Context Protocol (MCP) endpoint for AI agents
     * @example /api/Mcp/handle
     */
    public function handle(): McpResponse
    {
        $payload = $this->request->post;

        // 1. Validate JSON-RPC 2.0 envelope
        if (($payload['jsonrpc'] ?? null) !== '2.0' || !isset($payload['method']) || !is_string($payload['method'])) {
            return McpResponse::invalidRequest($payload['id'] ?? null, 'Expected JSON-RPC 2.0 request with method');
        }

        $id = $payload['id'] ?? null;
        $method = $payload['method'];
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

        // 2. Notifications have no "id" — respond with HTTP 202 Accepted
        if ($id === null) {
            return McpResponse::accepted();
        }

        // 3. Dispatch MCP methods
        return match ($method) {
            'initialize' => $this->handleInitialize($id),
            'ping' => McpResponse::pong($id),
            'tools/list' => $this->handleToolsList($id),
            'tools/call' => $this->handleToolCall($id, $params),
            'resources/list' => $this->handleResourcesList($id),
            'resources/read' => $this->handleResourceRead($id, $params),
            'prompts/list' => $this->handlePromptsList($id),
            'prompts/get' => $this->handlePromptGet($id, $params),
            default => McpResponse::methodNotFound($id, $method),
        };
    }

    private function handleInitialize(int|string $id): McpResponse
    {
        return McpResponse::initialize(
            id: $id,
            serverName: 'gemvc-store-mcp',
            serverVersion: '1.0.0',
            capabilities: [
                'tools' => ['listChanged' => false],
                'resources' => ['subscribe' => false, 'listChanged' => false],
                'prompts' => ['listChanged' => false],
            ],
            instructions: 'Use search_products to query the product catalog and get_product for full details.',
        )->withSessionId(bin2hex(random_bytes(16)));
    }

    private function handleToolsList(int|string $id): McpResponse
    {
        return McpResponse::toolsList($id, [
            [
                'name' => 'search_products',
                'description' => 'Search products by keyword and optional max price.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Search keyword'],
                        'maxPrice' => ['type' => 'number', 'description' => 'Maximum price in EUR'],
                    ],
                    'required' => ['query'],
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function handleToolCall(int|string $id, array $params): McpResponse
    {
        $toolName = is_string($params['name'] ?? null) ? $params['name'] : '';
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if ($toolName === 'search_products') {
            $query = is_string($args['query'] ?? null) ? trim($args['query']) : '';
            if ($query === '') {
                // Tool-level error (isError: true) so the LLM can self-correct its arguments
                return McpResponse::toolError($id, 'Argument "query" must be a non-empty string.');
            }

            // Reuse your existing GEMVC Controller/Model business logic
            $items = (new ProductController($this->request))->searchForMcp($query, $args['maxPrice'] ?? null);

            return McpResponse::toolText(
                id: $id,
                text: sprintf('Found %d matching products for "%s".', count($items), $query),
                structuredContent: ['query' => $query, 'items' => $items],
            );
        }

        return McpResponse::invalidParams($id, "Unknown tool: {$toolName}");
    }

    private function handleResourcesList(int|string $id): McpResponse
    {
        return McpResponse::resourcesList($id, [
            [
                'uri' => 'gemvc://store/policy',
                'name' => 'Shipping & Return Policy',
                'description' => 'Current shipping times and return rules',
                'mimeType' => 'text/markdown',
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function handleResourceRead(int|string $id, array $params): McpResponse
    {
        $uri = is_string($params['uri'] ?? null) ? $params['uri'] : '';

        return match ($uri) {
            'gemvc://store/policy' => McpResponse::resourceText(
                id: $id,
                uri: $uri,
                text: "# Return Policy\n\n30-day free returns on all orders.",
                mimeType: 'text/markdown',
            ),
            default => McpResponse::resourceNotFound($id, $uri),
        };
    }

    private function handlePromptsList(int|string $id): McpResponse
    {
        return McpResponse::promptsList($id, [
            [
                'name' => 'product_pitch',
                'description' => 'Generate a short sales pitch for a product',
                'arguments' => [
                    ['name' => 'productName', 'required' => true],
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function handlePromptGet(int|string $id, array $params): McpResponse
    {
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if ($name === 'product_pitch') {
            $product = is_string($args['productName'] ?? null) ? $args['productName'] : 'this product';

            return McpResponse::promptGet(
                id: $id,
                messages: [
                    [
                        'role' => 'user',
                        'content' => McpContent::text("Write a concise 2-sentence sales pitch for {$product}."),
                    ],
                ],
                description: 'Short product pitch prompt',
            );
        }

        return McpResponse::invalidParams($id, "Unknown prompt: {$name}");
    }
}
```

---

## More Developer Examples

### Example 2: Rich Multi-Modal Tool Results (`McpContent`)

Return text, images, audio, embedded resources, or resource links in a single `tools/call` response:

```php
use Gemvc\Response\Mcp\McpContent;
use Gemvc\Response\Mcp\McpResponse;

public function generateChart(int|string $id): McpResponse
{
    $pngBase64 = base64_encode((string) file_get_contents('/tmp/sales_chart.png'));

    return McpResponse::toolResult($id, [
        McpContent::text('Monthly revenue increased by 24% compared to last quarter.'),
        McpContent::image($pngBase64, 'image/png', ['audience' => ['user'], 'priority' => 0.9]),
        McpContent::resourceLink(
            uri: 'gemvc://reports/q4-revenue.csv',
            name: 'Q4 Revenue CSV',
            description: 'Raw dataset backing the chart',
            mimeType: 'text/csv',
        ),
    ], structuredContent: [
        'growthPercent' => 24,
        'currency' => 'EUR',
    ]);
}
```

### Example 3: Streamable HTTP (SSE) with Progress Notifications

For long-running tools (database indexing, AI inference, report generation), return `McpResponse::stream()`. Yielding associative string keys automatically emits SSE `id:` lines for stream resumability:

```php
use Gemvc\Response\Mcp\McpResponse;

public function reindexCatalog(int|string $id, string $progressToken): McpResponse
{
    $stream = static function () use ($id, $progressToken): \Generator {
        yield 'evt-1' => McpResponse::progressNotification($progressToken, 25, 100, 'Scanning tables...');
        // ... do work ...
        yield 'evt-2' => McpResponse::progressNotification($progressToken, 75, 100, 'Building embeddings...');
        // ... do work ...
        yield 'evt-3' => McpResponse::progressNotification($progressToken, 100, 100, 'Finalizing...');

        // Yield an McpResponse directly as the final JSON-RPC result
        yield 'evt-4' => McpResponse::toolText($id, 'Reindexed 1,420 products successfully.', false, [
            'indexed' => 1420,
        ]);
    };

    return McpResponse::stream($stream())
        ->withSessionId('sess-catalog-01')
        ->withProtocolVersion(McpResponse::DEFAULT_PROTOCOL_VERSION);
}
```

### Example 4: Securing an MCP Endpoint with GEMVC JWT Auth

Use `ProtectedApiService` (or `requireAuth()` in the constructor). Do not return 401 from `$this->request->auth()` in the method.

```php
class Catalog extends ProtectedApiService
{
    public function __construct(Request $request)
    {
        parent::__construct($request, ['admin', 'ai-agent']);
    }

    public function handle(): McpResponse
    {
        return $this->callController(new CatalogController($this->request))->handle();
    }
}
```

### Example 5: Testing Locally with `curl`

```bash
# 1. Initialize handshake
curl -i -X POST http://localhost:9501/api/Mcp/handle \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc": "2.0",
    "id": 1,
    "method": "initialize",
    "params": {
      "protocolVersion": "2025-06-18",
      "capabilities": {},
      "clientInfo": { "name": "curl-test", "version": "1.0.0" }
    }
  }'

# 2. List tools
curl -s -X POST http://localhost:9501/api/Mcp/handle \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'

# 3. Call a tool
curl -s -X POST http://localhost:9501/api/Mcp/handle \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc": "2.0",
    "id": 3,
    "method": "tools/call",
    "params": {
      "name": "search_products",
      "arguments": { "query": "laptop", "maxPrice": 1500 }
    }
  }'
```

### Example 6: Connecting an MCP Client (Cursor / Claude / Windsurf / Antigravity)

```json
{
  "mcpServers": {
    "gemvc-store": {
      "url": "https://api.example.com/api/Mcp/handle",
      "headers": {
        "Authorization": "Bearer YOUR_JWT_TOKEN"
      }
    }
  }
}
```

---

## Quick API Reference

### `McpResponse` Factories

| Method | Purpose | HTTP Status |
| :--- | :--- | :--- |
| `McpResponse::initialize(...)` | MCP handshake + `MCP-Protocol-Version` header | `200` |
| `McpResponse::pong($id)` | `ping` response (`result: {}`) | `200` |
| `McpResponse::toolsList($id, $tools, $nextCursor)` | `tools/list` | `200` |
| `McpResponse::toolResult($id, $content, $isError, $structuredContent)` | `tools/call` (multi-modal) | `200` |
| `McpResponse::toolText($id, $text, $isError, $structuredContent)` | `tools/call` (single text block) | `200` |
| `McpResponse::toolError($id, $message)` | Tool-level error (`isError: true`) | `200` |
| `McpResponse::resourcesList($id, $resources, $nextCursor)` | `resources/list` | `200` |
| `McpResponse::resourceRead($id, $contents)` | `resources/read` | `200` |
| `McpResponse::resourceText($id, $uri, $text, $mimeType)` | `resources/read` (single text) | `200` |
| `McpResponse::promptsList($id, $prompts, $nextCursor)` | `prompts/list` | `200` |
| `McpResponse::promptGet($id, $messages, $description)` | `prompts/get` | `200` |
| `McpResponse::accepted()` | Notification / client-response ack | `202` |
| `McpResponse::stream($messages)` | Streamable HTTP SSE (`text/event-stream`) | `200` |
| `McpResponse::result($id, $result)` | Generic JSON-RPC 2.0 result | `200` |
| `McpResponse::error($id, $code, $message, $data, $httpStatus)` | Generic JSON-RPC 2.0 error | `200` (customizable) |
| `McpResponse::parseError()` / `invalidRequest()` | `-32700` / `-32600` | `400` |
| `McpResponse::methodNotFound()` / `invalidParams()` / `internalError()` | `-32601` / `-32602` / `-32603` | `200` |
| `McpResponse::resourceNotFound($id, $uri)` | `-32002` | `200` |

### `McpContent` Builders

- `McpContent::text($text, $annotations)`
- `McpContent::image($base64Data, $mimeType, $annotations)`
- `McpContent::audio($base64Data, $mimeType, $annotations)`
- `McpContent::resourceText($uri, $text, $mimeType, $annotations)`
- `McpContent::resourceBlob($uri, $base64Blob, $mimeType, $annotations)`
- `McpContent::resourceLink($uri, $name, $description, $mimeType, $annotations)`

---

## Quality

```bash
composer phpstan   # PHPStan Level 9
composer test      # PHPUnit
```

## License

MIT
