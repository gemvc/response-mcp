<?php

declare(strict_types=1);

namespace Gemvc\Response\Mcp;

use Gemvc\Response\Contracts\DocumentableResponseInterface;
use Gemvc\Response\Contracts\ResponseDocSpec;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * Model Context Protocol (MCP) JSON-RPC 2.0 and Streamable HTTP (SSE) response for GEMVC
 * (Apache, Nginx PHP-FPM, FrankenPHP, and OpenSwoole).
 *
 * Supports:
 * - JSON-RPC 2.0 success & error responses (`application/json; charset=utf-8`)
 * - HTTP 202 Accepted responses for JSON-RPC notifications / client responses
 * - MCP Streamable HTTP Server-Sent Events (`text/event-stream; charset=utf-8`)
 * - First-class factories for `initialize`, `tools/list`, `tools/call`, `resources/list`,
 *   `resources/read`, `prompts/list`, `prompts/get`, and `ping`
 * - `Mcp-Session-Id` and `MCP-Protocol-Version` headers
 */
class McpResponse implements ResponseInterface, DocumentableResponseInterface
{
    public const JSONRPC_VERSION = '2.0';
    public const DEFAULT_PROTOCOL_VERSION = '2025-06-18';

    // Standard JSON-RPC 2.0 error codes
    public const ERROR_PARSE = -32700;
    public const ERROR_INVALID_REQUEST = -32600;
    public const ERROR_METHOD_NOT_FOUND = -32601;
    public const ERROR_INVALID_PARAMS = -32602;
    public const ERROR_INTERNAL = -32603;

    // MCP-specific error codes
    public const ERROR_RESOURCE_NOT_FOUND = -32002;

    /** @var array<string, mixed>|null */
    private ?array $payload = null;

    /** @var iterable<mixed>|null */
    private ?iterable $streamMessages = null;

    private int $statusCode;

    /** @var array<string, string|list<string>> */
    private array $headers;

    private bool $isEmptyBody;

    /**
     * @param array<string, mixed>|null $payload JSON-RPC 2.0 message payload (null for 202 Accepted or SSE stream)
     * @param int $statusCode HTTP status code
     * @param array<string, string|list<string>> $headers Additional HTTP headers
     * @param iterable<mixed>|null $streamMessages Optional iterable of JSON-RPC messages for Streamable HTTP SSE
     * @param bool $isEmptyBody True for HTTP 202 Accepted (empty response body)
     */
    public function __construct(
        ?array $payload = null,
        int $statusCode = 200,
        array $headers = [],
        ?iterable $streamMessages = null,
        bool $isEmptyBody = false,
    ) {
        $this->payload = $payload;
        $this->statusCode = $statusCode;
        $this->streamMessages = $streamMessages;
        $this->isEmptyBody = $isEmptyBody;

        if ($streamMessages !== null) {
            $defaultHeaders = [
                'Content-Type' => 'text/event-stream; charset=utf-8',
                'Cache-Control' => 'no-cache, no-transform',
                'X-Accel-Buffering' => 'no',
            ];
        } elseif ($isEmptyBody) {
            $defaultHeaders = [];
        } else {
            $defaultHeaders = [
                'Content-Type' => self::mediaType(),
            ];
        }

        $this->headers = array_merge($defaultHeaders, $headers);
    }

    /**
     * Create a generic JSON-RPC 2.0 success response.
     *
     * @param int|string|null $id JSON-RPC request ID
     * @param array<string, mixed>|object $result Result payload (empty array encodes as `{}`)
     * @param array<string, string|list<string>> $headers
     */
    public static function result(
        int|string|null $id,
        array|object $result,
        int $httpStatus = 200,
        array $headers = [],
    ): self {
        $normalizedResult = (is_array($result) && $result === []) ? new \stdClass() : $result;

        return new self([
            'jsonrpc' => self::JSONRPC_VERSION,
            'id' => $id,
            'result' => $normalizedResult,
        ], $httpStatus, $headers);
    }

    /**
     * Create a JSON-RPC 2.0 error response.
     *
     * @param int|string|null $id JSON-RPC request ID (null if request ID could not be parsed)
     * @param int $code JSON-RPC 2.0 or MCP error code (`ERROR_*`)
     * @param string $message Human-readable error message
     * @param mixed $data Optional structured error details
     * @param int $httpStatus HTTP status code (typically 200 for JSON-RPC errors, or 400/401/404 when appropriate)
     * @param array<string, string|list<string>> $headers
     */
    public static function error(
        int|string|null $id,
        int $code,
        string $message,
        mixed $data = null,
        int $httpStatus = 200,
        array $headers = [],
    ): self {
        $errorObj = [
            'code' => $code,
            'message' => $message,
        ];

        if ($data !== null) {
            $errorObj['data'] = $data;
        }

        return new self([
            'jsonrpc' => self::JSONRPC_VERSION,
            'id' => $id,
            'error' => $errorObj,
        ], $httpStatus, $headers);
    }

    /**
     * JSON-RPC 2.0 Parse Error (`-32700`).
     */
    public static function parseError(string $message = 'Parse error', mixed $data = null): self
    {
        return self::error(null, self::ERROR_PARSE, $message, $data, 400);
    }

    /**
     * JSON-RPC 2.0 Invalid Request (`-32600`).
     */
    public static function invalidRequest(
        int|string|null $id = null,
        string $message = 'Invalid Request',
        mixed $data = null,
    ): self {
        return self::error($id, self::ERROR_INVALID_REQUEST, $message, $data, 400);
    }

    /**
     * JSON-RPC 2.0 Method Not Found (`-32601`).
     */
    public static function methodNotFound(int|string|null $id, string $method = ''): self
    {
        $message = $method !== '' ? "Method not found: {$method}" : 'Method not found';
        return self::error($id, self::ERROR_METHOD_NOT_FOUND, $message);
    }

    /**
     * JSON-RPC 2.0 Invalid Params (`-32602`).
     */
    public static function invalidParams(
        int|string|null $id,
        string $message = 'Invalid params',
        mixed $data = null,
    ): self {
        return self::error($id, self::ERROR_INVALID_PARAMS, $message, $data);
    }

    /**
     * JSON-RPC 2.0 Internal Error (`-32603`).
     */
    public static function internalError(
        int|string|null $id,
        string $message = 'Internal error',
        mixed $data = null,
    ): self {
        return self::error($id, self::ERROR_INTERNAL, $message, $data);
    }

    /**
     * MCP Resource Not Found (`-32002`).
     */
    public static function resourceNotFound(int|string|null $id, string $uri): self
    {
        return self::error($id, self::ERROR_RESOURCE_NOT_FOUND, "Resource not found: {$uri}", ['uri' => $uri]);
    }

    /**
     * HTTP 202 Accepted response for JSON-RPC notifications or client responses
     * (per MCP Streamable HTTP specification).
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function accepted(array $headers = []): self
    {
        return new self(null, 202, $headers, null, true);
    }

    /**
     * MCP `initialize` handshake response.
     *
     * @param int|string $id
     * @param string $serverName Server identifier (e.g. `gemvc-mcp-server`)
     * @param string $serverVersion Server semantic version (e.g. `1.0.0`)
     * @param array<string, mixed> $capabilities Server capabilities map (e.g. `['tools' => ['listChanged' => false]]`)
     * @param string $protocolVersion Negotiated MCP protocol version
     * @param string|null $instructions Optional usage instructions for the AI client
     */
    public static function initialize(
        int|string $id,
        string $serverName,
        string $serverVersion,
        array $capabilities = [],
        string $protocolVersion = self::DEFAULT_PROTOCOL_VERSION,
        ?string $instructions = null,
    ): self {
        $normalizedCapabilities = [];
        foreach ($capabilities as $capName => $capConfig) {
            $normalizedCapabilities[$capName] = (is_array($capConfig) && $capConfig === [])
                ? new \stdClass()
                : $capConfig;
        }

        $result = [
            'protocolVersion' => $protocolVersion,
            'capabilities' => $normalizedCapabilities === [] ? new \stdClass() : $normalizedCapabilities,
            'serverInfo' => [
                'name' => $serverName,
                'version' => $serverVersion,
            ],
        ];

        if ($instructions !== null && $instructions !== '') {
            $result['instructions'] = $instructions;
        }

        return self::result($id, $result)->withProtocolVersion($protocolVersion);
    }

    /**
     * MCP `ping` response (`result: {}`).
     */
    public static function pong(int|string $id): self
    {
        return self::result($id, new \stdClass());
    }

    /**
     * MCP `tools/list` response.
     *
     * @param int|string $id
     * @param array<int|string, array<string, mixed>> $tools List of MCP tool definitions (`name`, `description`, `inputSchema`, ...)
     * @param string|null $nextCursor Optional pagination cursor
     */
    public static function toolsList(int|string $id, array $tools, ?string $nextCursor = null): self
    {
        $result = ['tools' => array_values($tools)];
        if ($nextCursor !== null) {
            $result['nextCursor'] = $nextCursor;
        }

        return self::result($id, $result);
    }

    /**
     * MCP `tools/call` response supporting rich content blocks and MCP 2025-06-18 `structuredContent`.
     *
     * @param int|string $id
     * @param array<int|string, array<string, mixed>> $content List of content blocks (see {@see McpContent})
     * @param bool $isError True when the tool executed and returned an application-level error
     * @param array<string, mixed>|null $structuredContent Optional structured JSON result matching tool `outputSchema`
     */
    public static function toolResult(
        int|string $id,
        array $content,
        bool $isError = false,
        ?array $structuredContent = null,
    ): self {
        $result = [
            'content' => array_values($content),
            'isError' => $isError,
        ];

        if ($structuredContent !== null) {
            $result['structuredContent'] = $structuredContent;
        }

        return self::result($id, $result);
    }

    /**
     * Convenience factory for a single text `tools/call` result.
     *
     * @param int|string $id
     * @param string $text Tool output text
     * @param bool $isError True for tool-level error
     * @param array<string, mixed>|null $structuredContent Optional structured JSON result
     */
    public static function toolText(
        int|string $id,
        string $text,
        bool $isError = false,
        ?array $structuredContent = null,
    ): self {
        return self::toolResult($id, [McpContent::text($text)], $isError, $structuredContent);
    }

    /**
     * Convenience factory for a tool-level execution error (`isError: true`).
     *
     * Per the MCP specification, tool execution failures should be returned with
     * `isError: true` inside a normal `tools/call` result so the LLM can self-correct.
     */
    public static function toolError(int|string $id, string $message): self
    {
        return self::toolText($id, $message, true);
    }

    /**
     * MCP `resources/list` response.
     *
     * @param int|string $id
     * @param array<int|string, array<string, mixed>> $resources List of MCP resource descriptors (`uri`, `name`, `mimeType`, ...)
     * @param string|null $nextCursor Optional pagination cursor
     */
    public static function resourcesList(int|string $id, array $resources, ?string $nextCursor = null): self
    {
        $result = ['resources' => array_values($resources)];
        if ($nextCursor !== null) {
            $result['nextCursor'] = $nextCursor;
        }

        return self::result($id, $result);
    }

    /**
     * MCP `resources/read` response.
     *
     * @param int|string $id
     * @param array<int|string, array<string, mixed>> $contents List of resource contents (`uri`, `mimeType`, `text` or `blob`)
     */
    public static function resourceRead(int|string $id, array $contents): self
    {
        return self::result($id, ['contents' => array_values($contents)]);
    }

    /**
     * Convenience factory for reading a single text resource (`resources/read`).
     */
    public static function resourceText(
        int|string $id,
        string $uri,
        string $text,
        string $mimeType = 'text/plain',
    ): self {
        return self::resourceRead($id, [[
            'uri' => $uri,
            'mimeType' => $mimeType,
            'text' => $text,
        ]]);
    }

    /**
     * MCP `prompts/list` response.
     *
     * @param int|string $id
     * @param array<int|string, array<string, mixed>> $prompts List of MCP prompt descriptors (`name`, `description`, `arguments`)
     * @param string|null $nextCursor Optional pagination cursor
     */
    public static function promptsList(int|string $id, array $prompts, ?string $nextCursor = null): self
    {
        $result = ['prompts' => array_values($prompts)];
        if ($nextCursor !== null) {
            $result['nextCursor'] = $nextCursor;
        }

        return self::result($id, $result);
    }

    /**
     * MCP `prompts/get` response.
     *
     * @param int|string $id
     * @param array<int|string, array<string, mixed>> $messages List of prompt messages (`role`, `content`)
     * @param string|null $description Optional prompt description
     */
    public static function promptGet(int|string $id, array $messages, ?string $description = null): self
    {
        $result = [];
        if ($description !== null) {
            $result['description'] = $description;
        }
        $result['messages'] = array_values($messages);

        return self::result($id, $result);
    }

    /**
     * Build a JSON-RPC 2.0 notification payload (no `id` field) for use inside {@see self::stream()}.
     *
     * @param array<string, mixed>|null $params
     * @return array<string, mixed>
     */
    public static function notification(string $method, ?array $params = null): array
    {
        $msg = [
            'jsonrpc' => self::JSONRPC_VERSION,
            'method' => $method,
        ];
        if ($params !== null) {
            $msg['params'] = $params;
        }

        return $msg;
    }

    /**
     * Build an MCP `notifications/progress` payload for use inside {@see self::stream()}.
     *
     * @return array<string, mixed>
     */
    public static function progressNotification(
        int|string $progressToken,
        int|float $progress,
        int|float|null $total = null,
        ?string $message = null,
    ): array {
        $params = [
            'progressToken' => $progressToken,
            'progress' => $progress,
        ];
        if ($total !== null) {
            $params['total'] = $total;
        }
        if ($message !== null) {
            $params['message'] = $message;
        }

        return self::notification('notifications/progress', $params);
    }

    /**
     * Create an MCP Streamable HTTP Server-Sent Events (`text/event-stream; charset=utf-8`) response.
     *
     * Each yielded item may be a JSON-RPC 2.0 array (e.g. from {@see self::progressNotification()}),
     * an {@see McpResponse} instance (whose JSON-RPC payload will be emitted as the final SSE message),
     * or a raw JSON string. When an iterable yields a string key, it is emitted as the SSE `id:` line
     * for resumable streams.
     *
     * @param iterable<mixed> $messages
     * @param array<string, string|list<string>> $headers
     */
    public static function stream(iterable $messages, int $httpStatus = 200, array $headers = []): self
    {
        return new self(null, $httpStatus, $headers, $messages, false);
    }

    /**
     * Attach the `Mcp-Session-Id` header (with header-injection protection).
     */
    public function withSessionId(string $sessionId): self
    {
        $this->headers['Mcp-Session-Id'] = str_replace(["\r", "\n", "\0"], '', $sessionId);
        return $this;
    }

    /**
     * Attach the `MCP-Protocol-Version` header (with header-injection protection).
     */
    public function withProtocolVersion(string $version): self
    {
        $this->headers['MCP-Protocol-Version'] = str_replace(["\r", "\n", "\0"], '', $version);
        return $this;
    }

    /**
     * Set a custom HTTP response header.
     *
     * @param string|list<string> $value
     */
    public function withHeader(string $name, string|array $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * Override the HTTP status code.
     */
    public function withStatus(int $statusCode): self
    {
        $this->statusCode = $statusCode;
        return $this;
    }

    /**
     * Return the raw JSON-RPC 2.0 payload array (null for 202 Accepted or SSE streams).
     *
     * @return array<string, mixed>|null
     */
    public function getPayload(): ?array
    {
        return $this->payload;
    }

    /**
     * Return true if this response is an MCP Streamable HTTP SSE stream.
     */
    public function isStreaming(): bool
    {
        return $this->streamMessages !== null;
    }

    /**
     * Serialize the JSON-RPC 2.0 body (empty string for 202 Accepted or SSE stream).
     */
    public function toJson(): string
    {
        if ($this->isEmptyBody || $this->payload === null) {
            return '';
        }

        $encoded = json_encode($this->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) ? $encoded : '{}';
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getContentType(): string
    {
        $ct = $this->headers['Content-Type'] ?? ($this->isEmptyBody ? '' : self::mediaType());
        return is_string($ct) ? $ct : self::mediaType();
    }

    /**
     * @return array<string, string|list<string>>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function show(): void
    {
        http_response_code($this->statusCode);
        foreach ($this->headers as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $single) {
                    header("{$name}: {$single}", false);
                }
            } else {
                header("{$name}: {$value}", true);
            }
        }

        if ($this->streamMessages !== null) {
            foreach ($this->streamMessages as $key => $message) {
                echo $this->formatSseEvent($message, is_string($key) ? $key : null);
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            }
            return;
        }

        if (!$this->isEmptyBody) {
            echo $this->toJson();
        }
    }

    public function showSwoole(object $response): void
    {
        foreach ($this->headers as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $single) {
                    // @phpstan-ignore-next-line
                    $response->header($name, $single);
                }
            } else {
                // @phpstan-ignore-next-line
                $response->header($name, $value);
            }
        }

        // @phpstan-ignore-next-line
        $response->status($this->statusCode);

        if ($this->streamMessages !== null) {
            foreach ($this->streamMessages as $key => $message) {
                // @phpstan-ignore-next-line
                $response->write($this->formatSseEvent($message, is_string($key) ? $key : null));
            }
            // @phpstan-ignore-next-line
            $response->end();
            return;
        }

        // @phpstan-ignore-next-line
        $response->end($this->isEmptyBody ? '' : $this->toJson());
    }

    public static function mediaType(): string
    {
        return 'application/json; charset=utf-8';
    }

    public static function documentExample(mixed $example, int $statusCode = 200): ResponseDocSpec
    {
        if (is_string($example) && $example !== '') {
            $body = $example;
        } elseif (is_array($example) && $example !== []) {
            $encoded = json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $body = is_string($encoded) ? $encoded : '{}';
        } else {
            $sample = [
                'jsonrpc' => self::JSONRPC_VERSION,
                'id' => 1,
                'result' => [
                    'content' => [
                        McpContent::text('Tool executed successfully'),
                    ],
                    'isError' => false,
                ],
            ];
            $encoded = json_encode($sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $body = is_string($encoded) ? $encoded : '{}';
        }

        return new ResponseDocSpec(
            mediaType: self::mediaType(),
            syntaxHint: ResponseDocSpec::SYNTAX_JSON,
            exampleBody: $body,
            statusCode: $statusCode,
            headers: [
                'MCP-Protocol-Version' => self::DEFAULT_PROTOCOL_VERSION,
            ],
            isStreaming: false,
            isBinary: false,
        );
    }

    private function formatSseEvent(mixed $message, ?string $eventId): string
    {
        if ($message instanceof self) {
            $payload = $message->toJson();
        } elseif (is_string($message)) {
            $payload = $message;
        } else {
            $encoded = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $payload = is_string($encoded) ? $encoded : '{}';
        }

        $out = '';
        if ($eventId !== null && $eventId !== '') {
            $safeId = str_replace(["\r", "\n", "\0"], '', $eventId);
            $out .= "id: {$safeId}\n";
        }
        $out .= "event: message\n";

        $lines = explode("\n", str_replace("\r\n", "\n", $payload));
        foreach ($lines as $line) {
            $out .= "data: {$line}\n";
        }

        return $out . "\n";
    }
}
