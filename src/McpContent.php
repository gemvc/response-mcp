<?php

declare(strict_types=1);

namespace Gemvc\Response\Mcp;

/**
 * Helper builders for Model Context Protocol (MCP) content blocks
 * used in `tools/call`, `prompts/get`, and embedded `resources/read` payloads.
 */
final class McpContent
{
    /**
     * Create a text content block (`type: "text"`).
     *
     * @param array<string, mixed>|null $annotations Optional MCP content annotations (e.g. `audience`, `priority`)
     * @return array<string, mixed>
     */
    public static function text(string $text, ?array $annotations = null): array
    {
        $block = [
            'type' => 'text',
            'text' => $text,
        ];

        if ($annotations !== null && $annotations !== []) {
            $block['annotations'] = $annotations;
        }

        return $block;
    }

    /**
     * Create a base64-encoded image content block (`type: "image"`).
     *
     * @param array<string, mixed>|null $annotations
     * @return array<string, mixed>
     */
    public static function image(string $base64Data, string $mimeType, ?array $annotations = null): array
    {
        $block = [
            'type' => 'image',
            'data' => $base64Data,
            'mimeType' => $mimeType,
        ];

        if ($annotations !== null && $annotations !== []) {
            $block['annotations'] = $annotations;
        }

        return $block;
    }

    /**
     * Create a base64-encoded audio content block (`type: "audio"`).
     *
     * @param array<string, mixed>|null $annotations
     * @return array<string, mixed>
     */
    public static function audio(string $base64Data, string $mimeType, ?array $annotations = null): array
    {
        $block = [
            'type' => 'audio',
            'data' => $base64Data,
            'mimeType' => $mimeType,
        ];

        if ($annotations !== null && $annotations !== []) {
            $block['annotations'] = $annotations;
        }

        return $block;
    }

    /**
     * Create an embedded text resource content block (`type: "resource"`).
     *
     * @param array<string, mixed>|null $annotations
     * @return array<string, mixed>
     */
    public static function resourceText(
        string $uri,
        string $text,
        string $mimeType = 'text/plain',
        ?array $annotations = null,
    ): array {
        $block = [
            'type' => 'resource',
            'resource' => [
                'uri' => $uri,
                'mimeType' => $mimeType,
                'text' => $text,
            ],
        ];

        if ($annotations !== null && $annotations !== []) {
            $block['annotations'] = $annotations;
        }

        return $block;
    }

    /**
     * Create an embedded binary (base64 blob) resource content block (`type: "resource"`).
     *
     * @param array<string, mixed>|null $annotations
     * @return array<string, mixed>
     */
    public static function resourceBlob(
        string $uri,
        string $base64Blob,
        string $mimeType,
        ?array $annotations = null,
    ): array {
        $block = [
            'type' => 'resource',
            'resource' => [
                'uri' => $uri,
                'mimeType' => $mimeType,
                'blob' => $base64Blob,
            ],
        ];

        if ($annotations !== null && $annotations !== []) {
            $block['annotations'] = $annotations;
        }

        return $block;
    }

    /**
     * Create a resource link content block (`type: "resource_link"`, MCP 2025-06-18).
     *
     * @param array<string, mixed>|null $annotations
     * @return array<string, mixed>
     */
    public static function resourceLink(
        string $uri,
        string $name,
        ?string $description = null,
        ?string $mimeType = null,
        ?array $annotations = null,
    ): array {
        $block = [
            'type' => 'resource_link',
            'uri' => $uri,
            'name' => $name,
        ];

        if ($description !== null) {
            $block['description'] = $description;
        }
        if ($mimeType !== null) {
            $block['mimeType'] = $mimeType;
        }
        if ($annotations !== null && $annotations !== []) {
            $block['annotations'] = $annotations;
        }

        return $block;
    }
}
