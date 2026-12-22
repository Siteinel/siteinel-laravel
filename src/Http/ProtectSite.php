<?php

namespace Siteinel\Laravel\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Siteinel\Laravel\Files;
use Siteinel\Laravel\Guard;
use Siteinel\Laravel\Siteinel;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Runs for every request, before routing. Whatever goes wrong in here, the visitor gets the page. */
final class ProtectSite
{
    public function __construct(private Siteinel $site) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (Files::mayServe($request)) {
            $file = $this->file($request);
            if ($file !== null) { // Open to everybody, like robots.txt. What the site has at the address wins.
                $response = $next($request);

                return $response->getStatusCode() === 404 ? $file : $response;
            }
        }
        $only = $this->site->only();
        // What the check script sends always goes to "/", whatever page it is on.
        $isChecked = $only === [] || $request->is(...$only) || Guard::isReport($request);
        if (! $isChecked || ! $this->site->enabled() || Siteinel::lets($request) || Siteinel::isOwnPath($request->path()) || $request->is(...(array) config('siteinel.except', []))) {
            return $next($request);
        }
        $guard = null;
        try {
            $guard = new Guard($this->site, $request, (int) Carbon::now()->getPreciseTimestamp(3));
            $answer = $guard->check();
        } catch (Throwable $e) {
            $this->site->note($e);

            return $next($request);
        }
        if ($answer !== null) {
            return $answer;
        }

        $response = $next($request);
        try {
            return $guard->finish($response);
        } catch (Throwable $e) {
            $this->site->note($e);

            return $response;
        }
    }

    private function file(Request $request): ?Response
    {
        try {
            return (new Files($this->site))->response($request);
        } catch (Throwable $e) {
            $this->site->note($e);

            return null;
        }
    }

    /** After the response was sent. */
    public function terminate(Request $request): void
    {
        $task = $request->attributes->get('siteinel.escalate');
        if (! is_array($task)) {
            return;
        }
        try {
            [$guard, $events] = $task;
            $guard->escalate($events);
        } catch (Throwable $e) {
            $this->site->note($e);
        }
    }
}
