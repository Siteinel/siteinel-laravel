<?php

namespace Siteinel\Laravel;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Files for AI that the package can serve itself: llms.txt, and the catalog that points AI clients to the site's
 * MCP server. A file or route of the site at the same address always wins. AI bots may read both, whatever is
 * closed to them.
 */
final class Files
{
    public const LLMS = '/llms.txt';

    public const CATALOG = '/.well-known/ai-catalog.json';

    public function __construct(private Siteinel $site) {}

    /** @return list<string> Paths that are served. */
    public function paths(): array
    {
        $settings = $this->site->settings();

        return array_values(array_filter([
            $settings['llms_txt'] !== '' ? self::LLMS : null,
            $settings['mcp_path'] !== '' ? self::CATALOG : null,
        ]));
    }

    /** Whether a request asks for one of the two addresses, before any setting is read. */
    public static function mayServe(Request $request): bool
    {
        return in_array($request->getRealMethod(), ['GET', 'HEAD'], true) && in_array('/'.ltrim($request->path(), '/'), [self::LLMS, self::CATALOG], true);
    }

    /** The file at the address of this request, or null when it is not served. */
    public function response(Request $request): ?Response
    {
        $path = '/'.ltrim($request->path(), '/');
        // Clients look for the catalog only at the top of the domain.
        if (! in_array($path, $this->paths(), true) || ($path === self::CATALOG && $request->getBaseUrl() !== '')) {
            return null;
        }

        return new Response($path === self::LLMS ? $this->site->settings()['llms_txt']."\n" : $this->catalog(), 200, [
            'Content-Type' => $path === self::LLMS ? 'text/plain; charset=utf-8' : 'application/ai-catalog+json',
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The AI Catalog of SEP-2127, with the Server Card of the MCP server inline. Nothing in it is secret. */
    public function catalog(): string
    {
        $host = $this->site->domain() !== '' ? $this->site->domain() : 'localhost';
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) config('app.name')))), 0, 80);

        return (string) json_encode([
            'specVersion' => '1.0',
            'entries' => [[
                'identifier' => 'urn:air:'.$host.':mcp:site',
                'type' => 'application/mcp-server-card+json',
                'data' => [
                    '$schema' => 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json',
                    'name' => implode('.', array_reverse(explode('.', $host))).'/site', // Reverse DNS, with one slash.
                    'version' => '1.0.0',
                    'description' => 'MCP server of '.($name !== '' ? $name : $host).'.',
                    'websiteUrl' => url('/'),
                    'remotes' => [['type' => 'streamable-http', 'url' => url($this->site->settings()['mcp_path'])]],
                ] + ($name !== '' ? ['title' => $name] : []),
            ]],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
