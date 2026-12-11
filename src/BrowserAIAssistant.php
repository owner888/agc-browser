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

    /** Parses a single SSE line (`data: {...}`) and returns its incremental delta text, or null. */
    public static function parseSseLine(string $line): ?string
    {
        $line = trim($line);
        if (!str_starts_with($line, 'data:')) { return null; }
        $payload = trim(substr($line, 5));
        if ($payload === '' || $payload === '[DONE]') { return null; }
        $data = json_decode($payload, true);
        if (!is_array($data)) { return null; }
        $delta = $data['choices'][0]['delta']['content'] ?? null;
        return is_string($delta) && $delta !== '' ? $delta : null;
    }

    /** Streams an OpenAI-compatible SSE response chunk-by-chunk, falling back to non-streaming JSON if provider ignores stream=true.
     * @param list<array{id:string,role:string,content:string}> $messages
     * @param ?array{title:string,url:string} $pageContext */
    public static function streamChat(string $endpoint, string $model, #[\SensitiveParameter] string $apiKey, array $messages, ?array $pageContext, \Closure $onDelta): string
    {
        if (!self::validEndpoint($endpoint)) {
            throw new InvalidArgumentException('AI endpoint must use HTTPS or loopback HTTP (127.0.0.1/localhost).');
        }
        $payload = self::buildPayload($model, $messages, $pageContext);
        $payload['stream'] = true;
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) { throw new RuntimeException('Could not encode AI request.'); }
        $headers = ['Content-Type: application/json', 'Accept: text/event-stream, application/json'];
        if (trim($apiKey) !== '') { $headers[] = 'Authorization: Bearer ' . trim($apiKey); }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $body, 'timeout' => 45, 'ignore_errors' => true,
        ]]);
        $fp = @fopen($endpoint, 'r', false, $ctx);
        if ($fp === false) { throw new RuntimeException('Could not reach AI provider endpoint.'); }
        $full = ''; $rawAll = '';
        try {
            while (!feof($fp)) {
                $line = fgets($fp, 8192);
                if ($line === false) { break; }
                $rawAll .= $line;
                if (($chunk = self::parseSseLine($line)) !== null) {
                    $full .= $chunk;
                    $onDelta($chunk, $full);
                }
            }
        } finally {
            fclose($fp);
        }
        if ($full !== '') { return trim($full); }
        $reply = self::parseReply($rawAll);
        $onDelta($reply, $reply);
        return $reply;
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
