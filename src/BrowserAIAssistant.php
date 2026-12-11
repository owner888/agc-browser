<?php
declare(strict_types=1);

namespace AgcBrowser;

use InvalidArgumentException;
use RuntimeException;

/** Opt-in BYOK / local-model AI Assistant client (OpenAI-compatible /v1/chat/completions; ref: Nook AIService). */
final class BrowserAIAssistant
{
    public const PROVIDERS = [
        'openai' => ['label' => 'OpenAI', 'endpoint' => 'https://api.openai.com/v1/chat/completions', 'model' => 'gpt-4o-mini'],
        'ollama' => ['label' => 'Ollama (Local)', 'endpoint' => 'http://127.0.0.1:11434/v1/chat/completions', 'model' => 'llama3.2'],
        'custom' => ['label' => 'Custom OpenAI-Compatible', 'endpoint' => '', 'model' => ''],
    ];

    /** Only HTTPS endpoints or explicit loopback (127.0.0.1 / localhost) HTTP endpoints are permitted. */
    public static function validEndpoint(string $url): bool
    {
        $u = trim($url);
        if ($u === '' || strlen($u) > 1024) { return false; }
        $parts = parse_url($u);
        if (!is_array($parts)) { return false; }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '') { return false; }
        if ($scheme === 'https') { return true; }
        return $scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    }

    /** @param list<array{id:string,role:string,content:string}> $messages
     * @param ?array{title:string,url:string} $pageContext
     * @return array<string,mixed> */
    public static function buildPayload(string $model, array $messages, ?array $pageContext = null): array
    {
        $system = 'You are AGC Browser Assistant. Be concise and helpful.';
        if ($pageContext !== null && ($pageContext['url'] ?? '') !== '') {
            $system .= "\nCurrent active tab: " . trim($pageContext['title']) . ' (' . $pageContext['url'] . ')';
        }
        $out = [['role' => 'system', 'content' => $system]];
        foreach (array_slice($messages, -20) as $m) {
            $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
            $out[] = ['role' => $role, 'content' => (string)$m['content']];
        }
        return ['model' => trim($model) !== '' ? trim($model) : 'gpt-4o-mini', 'messages' => $out, 'stream' => false];
    }

    /** Parses an OpenAI-compatible chat completion JSON response. */
    public static function parseReply(string $json): string
    {
        $data = json_decode($json, true);
        if (!is_array($data)) { throw new RuntimeException('Invalid AI provider response.'); }
        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            $err = $data['error']['message'] ?? null;
            throw new RuntimeException(is_string($err) && $err !== '' ? $err : 'AI provider returned an empty response.');
        }
        return trim($content);
    }

    /** @param list<array{id:string,role:string,content:string}> $messages
     * @param ?array{title:string,url:string} $pageContext */
    public static function sendChat(string $endpoint, string $model, #[\SensitiveParameter] string $apiKey, array $messages, ?array $pageContext = null): string
    {
        if (!self::validEndpoint($endpoint)) {
            throw new InvalidArgumentException('AI endpoint must use HTTPS or loopback HTTP (127.0.0.1/localhost).');
        }
        $body = json_encode(self::buildPayload($model, $messages, $pageContext), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) { throw new RuntimeException('Could not encode AI request.'); }
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if (trim($apiKey) !== '') { $headers[] = 'Authorization: Bearer ' . trim($apiKey); }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $body, 'timeout' => 30, 'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($endpoint, false, $ctx);
        if (!is_string($raw) || $raw === '') { throw new RuntimeException('Could not reach AI provider endpoint.'); }
        return self::parseReply($raw);
    }
}
