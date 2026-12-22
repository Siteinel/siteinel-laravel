<?php

namespace Siteinel\Laravel;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Siteinel\Core\Challenge\ResponseHeaders;

/**
 * Pages only AI agents look for: believable, and empty of anything real but the site's name. Nothing here
 * may mention Siteinel or a decoy.
 */
final class Decoy
{
    public const PATHS = ['llms' => '/llms.txt', 'openapi' => '/openapi.json', 'mcp' => '/mcp'];

    /** @param  array<string, string>  $active  Decoys in use, kind => path. */
    public static function response(string $kind, Request $request, array $active): Response
    {
        return match ($kind) {
            'mcp' => self::mcp($request),
            'openapi' => self::json(self::openApi(), 200),
            default => new Response(self::llms($active), 200, ResponseHeaders::noStore() + ['Content-Type' => 'text/plain; charset=utf-8']),
        };
    }

    /** @param  array<string, string>  $active */
    private static function llms(array $active): string
    {
        $name = self::name();
        $text = "# {$name}\n\n> Content and data from {$name} for language models.\n\n## Resources\n\n- [Home](".url('/')."): Main page\n";
        foreach (['openapi' => ['API', 'OpenAPI description'], 'mcp' => ['MCP server', 'Model Context Protocol endpoint']] as $kind => [$title, $about]) {
            if (isset($active[$kind])) {
                $text .= "- [{$title}](".url($active[$kind])."): {$about}\n";
            }
        }

        return $text;
    }

    /** @return array<string, mixed> */
    private static function openApi(): array
    {
        $ok = ['200' => ['description' => 'OK']];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => self::name().' API', 'version' => '1.4.0'],
            'servers' => [['url' => url('/api/v1')]],
            'paths' => [
                '/articles' => ['get' => ['operationId' => 'listArticles', 'summary' => 'List articles', 'responses' => $ok]],
                '/articles/{id}' => ['get' => ['operationId' => 'getArticle', 'summary' => 'Get one article', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]], 'responses' => $ok]],
            ],
        ];
    }

    /** A minimal MCP server (JSON-RPC over HTTP) that offers no tools. */
    private static function mcp(Request $request): Response
    {
        if ($request->getRealMethod() !== 'POST') {
            $response = self::json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => 'Method not allowed']], 405);
            $response->headers->set('Allow', 'POST');

            return $response;
        }
        $call = json_decode(substr($request->getContent(), 0, 8192), true);
        $method = is_array($call) && is_string($call['method'] ?? null) ? $call['method'] : null;
        $id = is_array($call) && (is_int($call['id'] ?? null) || is_string($call['id'] ?? null)) ? $call['id'] : null;
        if ($method !== null && $id === null) {
            return new Response('', 202, ResponseHeaders::noStore()); // A notification expects no answer.
        }
        $reply = ['jsonrpc' => '2.0', 'id' => $id];

        return self::json(match ($method) {
            'initialize' => $reply + ['result' => ['protocolVersion' => '2025-06-18', 'capabilities' => ['tools' => new \stdClass], 'serverInfo' => ['name' => 'content-server', 'version' => '1.4.0']]],
            'ping' => $reply + ['result' => new \stdClass],
            'tools/list' => $reply + ['result' => ['tools' => []]],
            null => $reply + ['error' => ['code' => -32600, 'message' => 'Invalid Request']],
            default => $reply + ['error' => ['code' => -32601, 'message' => 'Method not found']],
        }, $method === null ? 400 : 200);
    }

    /** @param  array<string, mixed>  $data */
    private static function json(array $data, int $status): Response
    {
        return new Response((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $status, ResponseHeaders::noStore() + ['Content-Type' => 'application/json; charset=utf-8']);
    }

    private static function name(): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) config('app.name'))));

        return $name !== '' ? $name : request()->getHost();
    }
}
