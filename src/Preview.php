<?php

namespace Siteinel\Laravel;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Siteinel\Core\Challenge\L0ChallengeService;
use Siteinel\Core\Challenge\L0Renderer;
use Siteinel\Core\Challenge\ResponseHeaders;
use Siteinel\Core\Support\VisitorText;

/** Shows the owner what a suspected visitor sees. Nothing is recorded, and nobody's access changes. */
final class Preview
{
    public const KINDS = ['captcha', 'block'];

    /** Reserved for documentation (RFC 5737). */
    private const IP = '192.0.2.1';

    public function __construct(private Siteinel $site) {}

    public function respond(Request $request, string $kind): Response
    {
        $language = VisitorText::negotiate($request->headers->get('Accept-Language'));
        if ($kind === 'block' && $this->site->settings()['blocked_page']) {
            return BlockedPage::response($request, $this->site->domain(), self::IP, 'list');
        }
        if ($kind === 'block') {
            return new Response(VisitorText::get('Access denied.', $language)."\n", 403, ResponseHeaders::noStore() + ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $service = new L0ChallengeService($this->site->secret());
        $now = (int) Carbon::now()->getPreciseTimestamp(3);
        $ip = Guard::visitor($request)->address;
        $error = null;
        $sound = $request->input(L0Renderer::FIELD_SOUND) === '1';
        $token = $request->input(L0Renderer::FIELD_TOKEN);
        $answer = $request->input(L0Renderer::FIELD_ANSWER);
        if (is_string($token)) {
            if ($service->verify($token, is_string($answer) ? $answer : '', $ip, $now)->passed) {
                return new Response(__('That was right. A visitor would now see your page.')."\n", 200, ResponseHeaders::noStore() + ['Content-Type' => 'text/plain; charset=utf-8']);
            }
            $error = 'That was not right. Please try again.';
        }
        $challenge = $sound ? $service->issueSound($ip, $now) : $service->issue($ip, $now);

        return new Response(L0Renderer::render($challenge, $request->getBaseUrl().$request->getPathInfo(), '', $error, $language), 403, ResponseHeaders::noStore() + ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
