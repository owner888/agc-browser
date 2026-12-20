<?php

declare(strict_types=1);

namespace AgcBrowser;

use InvalidArgumentException;
use MyPHP\Plugins\MCP\McpServer;
use RuntimeException;

/** AGC Browser DevMCPServer built on reusable MyPHP\Plugins\MCP\McpServer (never exposes Private windows). */
final class BrowserDevMcpServer
{
    public const DEFAULT_PORT = 47823;

    private readonly McpServer $server;

    public function __construct(
        private readonly BrowserApplication $app,
        ?string $tokenFile = null,
        int $port = self::DEFAULT_PORT,
    ) {
        $this->server = new McpServer('agc-browser-devmcp', '0.0.1', $tokenFile, $port);
        $this->registerBrowserTools();
    }

    public function isRunning(): bool
    {
        return $this->server->isRunning();
    }

    public function port(): int
    {
        return $this->server->port();
    }

    public function token(): string
    {
        return $this->server->token();
    }

    public function loadOrCreateToken(): string
    {
        return $this->server->loadOrCreateToken();
    }

    public function start(): bool
    {
        return $this->server->start();
    }

    public function stop(): void
    {
        $this->server->stop();
    }

    public function poll(): void
    {
        $this->server->poll();
    }

    /** @param array<string,string> $headers @return array{status:int,body:array<string,mixed>} */
    public function handleHttpRequest(string $method, string $path, array $headers, string $body): array
    {
        return $this->server->handleHttpRequest($method, $path, $headers, $body);
    }

    private function regularState(): BrowserState
    {
        foreach ($this->app->windows() as $w) {
            if (!$w->isPrivate() && !$w->miniMode) {
                return $w;
            }
        }
        throw new RuntimeException('No regular browser window is open');
    }

    private function registerBrowserTools(): void
    {
        $empty = ['type' => 'object', 'properties' => new \stdClass()];
        $this->server->registerTool('list_spaces', 'List regular browser Spaces', $empty, function (): array {
            $state = $this->regularState();
            $out = [];
            foreach ($state->spaces->items as $sp) {
                $out[] = [
                    'id' => $sp->spaceId,
                    'name' => $sp->name,
                    'selected' => $sp->spaceId === $state->spaces->selection,
                ];
            }
            return ['spaces' => $out];
        });
        $this->server->registerTool(
            'list_tabs',
            'List tabs in regular windows (excludes Private windows)',
            $empty,
            function (): array {
                $state = $this->regularState();
                $out = [];
                foreach ($state->tabs->items as $t) {
                    $out[] = [
                        'id' => $t['id'],
                        'spaceId' => $t['spaceId'],
                        'title' => $t['title'],
                        'url' => $t['pendingUrl'] ?? $t['url'],
                        'active' => $t['id'] === $state->tabs->selection,
                    ];
                }
                return ['tabs' => $out];
            },
        );
        $this->server->registerTool(
            'get_active_tab',
            'Get the active tab in the regular window',
            $empty,
            function (): array {
                $t = $this->regularState()->tabs->active();
                return (
                    $t === null
                        ? ['tab' => null]
                        : ['tab' => [
                            'id' => $t['id'],
                            'spaceId' => $t['spaceId'],
                            'title' => $t['title'],
                            'url' => $t['pendingUrl'] ?? $t['url'],
                        ]]
                );
            },
        );
        $this->server->registerTool(
            'open_tab',
            'Open an http(s) URL in a regular window tab',
            [
                'type' => 'object',
                'properties' => ['url' => ['type' => 'string'], 'space' => ['type' => 'string']],
                'required' => ['url'],
            ],
            function (array $args): array {
                $state = $this->regularState();
                $url = is_string($args['url'] ?? null) ? trim($args['url']) : '';
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                if ($scheme !== 'http' && $scheme !== 'https') {
                    throw new InvalidArgumentException('Only http(s) URLs are allowed');
                }
                if (
                    is_string($args['space'] ?? null)
                    && $args['space'] !== ''
                    && ($sp = $state->findSpaceByNameOrId($args['space'])) !== null
                ) {
                    $state->switchSpace($sp);
                }
                $tid = $state->tabs->add($url, true, $state->activeProfile(), $state->spaces->selection);
                $state->selectionChanged();
                return ['tabId' => $tid, 'url' => $url, 'spaceId' => $state->spaces->selection];
            },
        );
        $this->server->registerTool(
            'close_tab',
            'Close a regular tab by ID',
            ['type' => 'object', 'properties' => ['tabId' => ['type' => 'string']], 'required' => ['tabId']],
            function (array $args): array {
                $state = $this->regularState();
                $tid = is_string($args['tabId'] ?? null) ? $args['tabId'] : '';
                if ($tid === '' || !isset($state->tabs->items[$tid])) {
                    throw new InvalidArgumentException('Unknown tabId');
                }
                $state->closeTab($tid);
                return ['closed' => $tid];
            },
        );
        $this->server->registerTool(
            'switch_space',
            'Switch active Space by name or ID',
            ['type' => 'object', 'properties' => ['space' => ['type' => 'string']], 'required' => ['space']],
            function (array $args): array {
                $state = $this->regularState();
                $sp = is_string($args['space'] ?? null) ? $state->findSpaceByNameOrId($args['space']) : null;
                if ($sp === null) {
                    throw new InvalidArgumentException('Unknown Space');
                }
                $state->switchSpace($sp);
                return ['spaceId' => $sp, 'name' => $state->spaces->items[$sp]->name];
            },
        );
    }
}
