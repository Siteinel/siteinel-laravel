<?php

namespace Siteinel\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Siteinel\Laravel\Sync;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class SiteinelController
{
    /** The browser check. Its address changes with the version, so it may be kept. */
    public function script(): BinaryFileResponse
    {
        return response()->file(dirname(__DIR__, 2).'/resources/js/check.js', ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=604800']);
    }

    /** Updates from the App. The signature in the headers is the login. */
    public function push(Request $request, Sync $sync): JsonResponse
    {
        $headers = array_map(static fn (array $values): string => (string) $values[0], $request->headers->all());
        [$status, $body] = $sync->receive('POST', explode('?', $request->getRequestUri(), 2)[0], $headers, $request->getContent());

        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
