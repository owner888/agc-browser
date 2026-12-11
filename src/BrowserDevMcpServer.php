<?php
declare(strict_types=1);

namespace AgcBrowser;

/** Opt-in local DevMCPServer (JSON-RPC 2.0 MCP over loopback HTTP 127.0.0.1 with 0600 bearer token; ref: Nook DevMCPServer).
 * Disabled by default; never exposes Private windows or unsafe non-http(s) URLs. */
final class BrowserDevMcpServer
{
    public const DEFAULT_PORT = 47823;
    public const PROTOCOL_VERSION = '2025-03-26';

    private string $token = '';
    /** @var resource|null */
    private mixed $socket = null;
    private bool $running = false;
    private int $port;

    public function __construct(
        private readonly BrowserApplication $app,
        private readonly ?string $tokenFile = null,
        int $port = self::DEFAULT_PORT,
    ) {
        $this->port = max(1024, min(65535, $port));
    }

    public function isRunning(): bool { return $this->running; }
    public function port(): int { return $this->port; }
    public function token(): string { return $this->token; }

    public function loadOrCreateToken(): string
    {
        if ($this->token !== '') { return $this->token; }
        if ($this->tokenFile !== null && is_file($this->tokenFile)) {
            $existing = trim((string)@file_get_contents($this->tokenFile));
            if (strlen($existing) >= 32) { return $this->token = $existing; }
        }
        $fresh = bin2hex(random_bytes(32));
        if ($this->tokenFile !== null) {
            $dir = dirname($this->tokenFile);
            if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
            @file_put_contents($this->tokenFile, $fresh . "\n");
            @chmod($this->tokenFile, 0600);
        }
        return $this->token = $fresh;
    }

    public function start(): bool
    {
        if ($this->running) { return true; }
        $this->loadOrCreateToken();
        $sock = @stream_socket_server("tcp://127.0.0.1:{$this->port}", $errno, $errstr);
        if ($sock === false) { return false; }
        stream_set_blocking($sock, false);
        $this->socket = $sock;
        $this->running = true;
        return true;
    }

    public function stop(): void
    {
        if ($this->socket !== null) {
            @fclose($this->socket);
            $this->socket = null;
        }
        $this->running = false;
    }

    /** Polls one pending loopback connection without blocking the UI thread. */
    public function poll(): void
    {
        if (!$this->running || $this->socket === null) { return; }
        $conn = @stream_socket_accept($this->socket, 0);
        if ($conn === false) { return; }
        stream_set_timeout($conn, 2);
        $raw = (string)@fread($conn, 65536);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        $reqLine = explode(' ', $lines[0] ?? '');
        $method = strtoupper($reqLine[0] ?? 'GET');
        $path = $reqLine[1] ?? '/';
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        $resp = $this->handleHttpRequest($method, $path, $headers, $body);
        $json = json_encode($resp['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $statusText = match ($resp['status']) { 200 => 'OK', 401 => 'Unauthorized', 404 => 'Not Found', 405 => 'Method Not Allowed', default => 'Bad Request' };
        $http = "HTTP/1.1 {$resp['status']} {$statusText}\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\nConnection: close\r\n\r\n{$json}";
        @fwrite($conn, $http);
        @fclose($conn);
    }

    /** Pure request dispatcher (also used directly in headless security & protocol tests).
     * @param array<string,string> $headers
     * @return array{status:int,body:array<string,mixed>} */
    public function handleHttpRequest(string $method, string $path, array $headers, string $body): array
    {
        $tok = $this->loadOrCreateToken();
        $normHeaders = [];
        foreach ($headers as $k => $v) { $normHeaders[strtolower($k)] = trim($v); }
        $auth = $normHeaders['authorization'] ?? '';
        if (!str_starts_with($auth, 'Bearer ') || !hash_equals($tok, substr($auth, 7))) {
            return ['status' => 401, 'body' => ['error' => 'Unauthorized']];
        }
        $cleanPath = parse_url($path, PHP_URL_PATH) ?: '/';
        if ($cleanPath !== '/mcp') {
            return ['status' => 404, 'body' => ['error' => 'Not found']];
        }
        if (strtoupper($method) !== 'POST') {
            return ['status' => 405, 'body' => ['error' => 'Method not allowed']];
        }
        $rpc = json_decode($body, true);
        if (!is_array($rpc) || !isset($rpc['method']) || !is_string($rpc['method'])) {
            return ['status' => 400, 'body' => ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid JSON-RPC request']]];
        }
        $id = $rpc['id'] ?? null;
        $params = is_array($rpc['params'] ?? null) ? $rpc['params'] : [];
        return ['status' => 200, 'body' => $this->dispatchRpc($id, $rpc['method'], $params)];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function dispatchRpc(mixed $id, string $method, array $params): array
    {
        if ($method === 'initialize') {
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'serverInfo' => ['name' => 'agc-browser-devmcp', 'version' => '0.0.1'],
                'capabilities' => ['tools' => new \stdClass()],
            ]];
        }
        if ($method === 'tools/list') {
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => [
                ['name' => 'list_spaces', 'description' => 'List regular browser Spaces', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
                ['name' => 'list_tabs', 'description' => 'List tabs in regular windows (excludes Private windows)', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
                ['name' => 'get_active_tab', 'description' => 'Get the active tab in the regular window', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
                ['name' => 'open_tab', 'description' => 'Open an http(s) URL in a regular window tab', 'inputSchema' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string'], 'space' => ['type' => 'string']], 'required' => ['url']]],
                ['name' => 'close_tab', 'description' => 'Close a regular tab by ID', 'inputSchema' => ['type' => 'object', 'properties' => ['tabId' => ['type' => 'string']], 'required' => ['tabId']]],
                ['name' => 'switch_space', 'description' => 'Switch active Space by name or ID', 'inputSchema' => ['type' => 'object', 'properties' => ['space' => ['type' => 'string']], 'required' => ['space']]],
            ]]];
        }
        if ($method === 'tools/call') {
            $name = is_string($params['name'] ?? null) ? $params['name'] : '';
            $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            return $this->callTool($id, $name, $args);
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Unknown method: ' . $method]];
    }

    private function regularState(): ?BrowserState
    {
        foreach ($this->app->windows() as $w) {
            if (!$w->isPrivate() && !$w->miniMode) { return $w; }
        }
        return null;
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    private function callTool(mixed $id, string $name, array $args): array
    {
        $state = $this->regularState();
        if ($state === null) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32000, 'message' => 'No regular browser window is open']];
        }
        $ok = static fn(mixed $payload): array => [
            'jsonrpc' => '2.0', 'id' => $id,
            'result' => ['content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}']]],
        ];
        if ($name === 'list_spaces') {
            $out = [];
            foreach ($state->spaces->items as $sp) {
                $out[] = ['id' => $sp->spaceId, 'name' => $sp->name, 'selected' => $sp->spaceId === $state->spaces->selection];
            }
            return $ok(['spaces' => $out]);
        }
        if ($name === 'list_tabs') {
            $out = [];
            foreach ($state->tabs->items as $t) {
                $out[] = ['id' => $t['id'], 'spaceId' => $t['spaceId'], 'title' => $t['title'], 'url' => $t['pendingUrl'] ?? $t['url'], 'active' => $t['id'] === $state->tabs->selection];
            }
            return $ok(['tabs' => $out]);
        }
        if ($name === 'get_active_tab') {
            $t = $state->tabs->active();
            return $ok($t === null ? ['tab' => null] : ['tab' => ['id' => $t['id'], 'spaceId' => $t['spaceId'], 'title' => $t['title'], 'url' => $t['pendingUrl'] ?? $t['url']]]);
        }
        if ($name === 'open_tab') {
            $url = is_string($args['url'] ?? null) ? trim($args['url']) : '';
            $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
            if ($scheme !== 'http' && $scheme !== 'https') {
                return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Only http(s) URLs are allowed']];
            }
            if (is_string($args['space'] ?? null) && $args['space'] !== '') {
                $sp = $state->findSpaceByNameOrId($args['space']);
                if ($sp !== null) { $state->switchSpace($sp); }
            }
            $tid = $state->tabs->add($url, true, $state->activeProfile(), $state->spaces->selection);
            $state->selectionChanged();
            return $ok(['tabId' => $tid, 'url' => $url, 'spaceId' => $state->spaces->selection]);
        }
        if ($name === 'close_tab') {
            $tid = is_string($args['tabId'] ?? null) ? $args['tabId'] : '';
            if ($tid === '' || !isset($state->tabs->items[$tid])) {
                return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown tabId']];
            }
            $state->closeTab($tid);
            return $ok(['closed' => $tid]);
        }
        if ($name === 'switch_space') {
            $q = is_string($args['space'] ?? null) ? $args['space'] : '';
            $sp = $state->findSpaceByNameOrId($q);
            if ($sp === null) {
                return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown Space']];
            }
            $state->switchSpace($sp);
            return $ok(['spaceId' => $sp, 'name' => $state->spaces->items[$sp]->name]);
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Unknown tool: ' . $name]];
    }
}
