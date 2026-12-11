<?php
declare(strict_types=1);

namespace AgcBrowser;

use InvalidArgumentException;
use RuntimeException;

/** Standard JSON-RPC 2.0 HTTP MCP Client for AI Sidebar tool calling (ref: Nook AIManager/MCP). */
final class BrowserMcpClient
{
    /** Sends a JSON-RPC 2.0 request to an HTTPS or loopback HTTP MCP server.
     * @param array<string,mixed> $params @return array<string,mixed> */
    public static function rpc(string $endpoint, string $method, array $params = [], #[\SensitiveParameter] string $bearerToken = ''): array
    {
        if (!BrowserAIAssistant::validEndpoint($endpoint)) {
            throw new InvalidArgumentException('MCP server URL must use HTTPS or loopback HTTP (127.0.0.1/localhost).');
        }
        $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? new \stdClass() : $params], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) { throw new RuntimeException('Could not encode MCP request.'); }
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if (trim($bearerToken) !== '') { $headers[] = 'Authorization: Bearer ' . trim($bearerToken); }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $payload, 'timeout' => 15, 'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($endpoint, false, $ctx);
        if (!is_string($raw) || $raw === '') { throw new RuntimeException('MCP server did not respond.'); }
        return self::parseResponse($raw);
    }

    /** @return array<string,mixed> */
    public static function parseResponse(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) { throw new RuntimeException('Invalid JSON-RPC response from MCP server.'); }
        if (isset($data['error']) && is_array($data['error'])) {
            throw new RuntimeException((string)($data['error']['message'] ?? 'MCP tool error'));
        }
        return is_array($data['result'] ?? null) ? $data['result'] : [];
    }

    /** @return list<array{name:string,description:string}> */
    public static function listTools(string $endpoint, #[\SensitiveParameter] string $bearerToken = ''): array
    {
        $res = self::rpc($endpoint, 'tools/list', [], $bearerToken);
        $out = [];
        foreach ((is_array($res['tools'] ?? null) ? $res['tools'] : []) as $t) {
            if (is_array($t) && is_string($t['name'] ?? null) && $t['name'] !== '') {
                $out[] = ['name' => $t['name'], 'description' => (string)($t['description'] ?? '')];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $arguments */
    public static function callTool(string $endpoint, string $name, array $arguments = [], #[\SensitiveParameter] string $bearerToken = ''): string
    {
        $res = self::rpc($endpoint, 'tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass() : $arguments], $bearerToken);
        $parts = [];
        foreach ((is_array($res['content'] ?? null) ? $res['content'] : []) as $item) {
            if (is_array($item) && is_string($item['text'] ?? null)) { $parts[] = $item['text']; }
        }
        return $parts !== [] ? implode("\n", $parts) : (json_encode($res, JSON_UNESCAPED_SLASHES) ?: '{}');
    }
}
