<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Plugins\AI\ChatClient;

/** Thin AGC Browser adapter over MyPHP\Plugins\AI\ChatClient. */
final class BrowserAIAssistant
{
    public const PROVIDERS = ChatClient::PROVIDERS;

    public static function validEndpoint(string $url): bool
    {
        return ChatClient::validEndpoint($url);
    }

    public static function parseReply(string $json): string
    {
        return ChatClient::parseReply($json);
    }

    public static function parseSseLine(string $line): ?string
    {
        return ChatClient::parseSseLine($line);
    }

    /** @param ?array{title:string,url:string} $pageContext */
    private static function systemPrompt(?array $pageContext): string
    {
        $sys = 'You are AGC Browser Assistant. Be concise and helpful.';
        if ($pageContext !== null && ($pageContext['url'] ?? '') !== '') {
            $sys .= "\nCurrent active tab: " . trim($pageContext['title']) . ' (' . $pageContext['url'] . ')';
        }
        return $sys;
    }

    /** @param list<array{id:string,role:string,content:string}> $messages @param ?array{title:string,url:string} $pageContext */
    public static function sendChat(
        string $endpoint,
        string $model,
        #[\SensitiveParameter]
        string $apiKey,
        array $messages,
        ?array $pageContext = null,
    ): string {
        return ChatClient::send($endpoint, $model, $apiKey, $messages, self::systemPrompt($pageContext));
    }

    /** @param list<array{id:string,role:string,content:string}> $messages @param ?array{title:string,url:string} $pageContext */
    public static function streamChat(
        string $endpoint,
        string $model,
        #[\SensitiveParameter]
        string $apiKey,
        array $messages,
        ?array $pageContext,
        \Closure $onDelta,
    ): string {
        return ChatClient::stream($endpoint, $model, $apiKey, $messages, self::systemPrompt($pageContext), $onDelta);
    }
}
