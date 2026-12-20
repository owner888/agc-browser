<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Plugins\MCP\McpClient;

/** Thin AGC Browser adapter over MyPHP\Plugins\MCP\McpClient. */
final class BrowserMcpClient
{
    /** @param array<string,mixed> $params @return array<string,mixed> */
    public static function rpc(
        string $endpoint,
        string $method,
        array $params = [],
        #[\SensitiveParameter]
        string $bearerToken = '',
    ): array {
        return McpClient::rpc($endpoint, $method, $params, $bearerToken);
    }

    /** @return array<string,mixed> */
    public static function parseResponse(string $json): array
    {
        return McpClient::parseResponse($json);
    }

    /** @return list<array{name:string,description:string}> */
    public static function listTools(string $endpoint, #[\SensitiveParameter] string $bearerToken = ''): array
    {
        return McpClient::listTools($endpoint, $bearerToken);
    }

    /** @param array<string,mixed> $arguments */
    public static function callTool(
        string $endpoint,
        string $name,
        array $arguments = [],
        #[\SensitiveParameter]
        string $bearerToken = '',
    ): string {
        return McpClient::callTool($endpoint, $name, $arguments, $bearerToken);
    }
}
