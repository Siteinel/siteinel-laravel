<?php

namespace Siteinel\Laravel;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Siteinel\Core\AiAgent\PathRules;
use Siteinel\Core\Api\ApiException;
use Siteinel\Core\Api\FailureType;
use Siteinel\Core\Behavior\BrowserSignals;
use Siteinel\Core\Behavior\Detection;
use Siteinel\Core\Behavior\Event;
use Siteinel\Core\Behavior\EventType;
use Siteinel\Core\Behavior\Suspicion;
use Siteinel\Core\Challenge\AllowToken;
use Siteinel\Core\Challenge\AppChallengeRenderer;
use Siteinel\Core\Challenge\L0ChallengeService;
use Siteinel\Core\Challenge\L0Renderer;
use Siteinel\Core\Challenge\ResponseHeaders;
use Siteinel\Core\Country\CountryFile;
use Siteinel\Core\Country\VisitorCountry;
use Siteinel\Core\Decision\Action;
use Siteinel\Core\Decision\ChallengeSource;
use Siteinel\Core\Decision\Context;
use Siteinel\Core\Decision\Decision;
use Siteinel\Core\Decision\DecisionEngine;
use Siteinel\Core\Ip\VisitorAddress;
use Siteinel\Core\Stats\Outcome;
use Siteinel\Core\Support\VisitorText;
use Siteinel\Laravel\Storage\FailedCaptchas;
use Siteinel\Laravel\Storage\Suspects;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Throwable;

/** Decides about one visit, in the same order as every Siteinel client: user agent, IP, behavior. */
final class Guard
{
    public const HEADER = 'X-Siteinel';

    public const REPORT_FIELD = 'siteinel_signal';

    /** On the script tag, so a page that carries the check can be told from one that does not. */
    public const SCRIPT_MARK = 'data-siteinel-check';

    private const BREAKER = 'siteinel:breaker';

    private const BREAKER_FAILURES = 3;

    private const BREAKER_SECONDS = 300;

    private const LOCAL_CHALLENGE_TTL = 3600;

    /** Reason of a Decision made here: see FailedCaptchas. */
    private const FAILED_CAPTCHAS = 'failed_captchas';

    /** Decisions that wrong captchas do not change: refused by name, or let in for who they are. */
    private const SETTLED = ['ai_user_agent', 'search_engine_blocked', 'search_engine', 'invalid_ip', 'allow_token', 'ai_allowed_url', 'country_blocked'];

    private ?Behavior $behavior = null;

    private ?Decision $decision = null;

    private VisitorAddress $visitor;

    public function __construct(private Siteinel $site, private Request $request, private int $nowMs)
    {
        $this->visitor = self::visitor($request);
    }

    /** The answer for a visitor who does not get the page, or null to let the request through. */
    public function check(): ?Response
    {
        $decision = $this->decide();
        $now = $this->now();

        if ($decision->action === Action::Allow || $decision->action === Action::Track) {
            if (! self::isReport($this->request)) {
                $this->countVisit($decision);

                return null;
            }
            if ($this->settings()['behavior_check'] && $decision->reason !== 'search_engine' && $this->isSameOrigin()) {
                $page = $this->request->request->all()['page'] ?? null;
                $event = $this->behavior()->report($this->ip(), $this->userAgent(), is_string($page) ? $page : '/', $this->request->request->all(), $now);
                $this->weigh($event === null ? [] : [$event]);
            }

            return new Response('', 204, ResponseHeaders::noStore());
        }
        if ($decision->action === Action::Block) {
            // Not for a verdict of the App (escalation_…): it counted that one when it answered.
            match ($decision->reason) {
                'ai_user_agent' => $this->noteRefusal(EventType::AiAgent),
                'listed_confirmed' => $this->noteRefusal(EventType::ListBlock),
                self::FAILED_CAPTCHAS => $this->noteFailedCaptchas($this->blockedUntil() ?? $now),
                default => null,
            };

            if (! self::isReport($this->request)) {
                $this->countVisit($decision);
            }

            // Decided before any answer is looked at: a blocked address can never earn an allow cookie.
            return $this->refuse($decision->reason);
        }

        // The answer comes from our own page. Another site must not be able to answer wrongly for its visitors.
        $isPost = $this->request->getRealMethod() === 'POST' && $this->request->headers->get('Sec-Fetch-Site') !== 'cross-site';
        $post = $isPost ? $this->request->request->all() : [];
        if (is_string($post[AppChallengeRenderer::FIELD_ID] ?? null) && $this->site->plan()->hasAppChallenge()) {
            return $this->verifyApp($post[AppChallengeRenderer::FIELD_ID], AppChallengeRenderer::answerFrom($post, $this->site->secret()), $decision);
        }
        $sound = ($post[L0Renderer::FIELD_SOUND] ?? null) === '1';
        if (is_string($post[L0Renderer::FIELD_TOKEN] ?? null)) {
            $answer = $post[L0Renderer::FIELD_ANSWER] ?? '';

            return $this->verifyLocal($post[L0Renderer::FIELD_TOKEN], is_string($answer) ? $answer : '', $sound);
        }
        if ($sound) {
            return $this->localChallenge(null, true);
        }
        $this->count('challenged');
        if (! self::isReport($this->request)) {
            $this->countVisit($decision);
        }

        return $this->challengeFor($decision);
    }

    /** Look at a visit that was let through, now that its page is ready: add the script, judge the behavior, serve decoys. */
    public function finish(BaseResponse $response): BaseResponse
    {
        $decision = $this->decide();
        $searchEngine = $decision->reason === 'search_engine';
        if ($response->getStatusCode() === 404 && ($decoy = $this->decoy($searchEngine)) !== null) {
            return $decoy;
        }
        $check = $this->settings()['behavior_check'];
        $hasScript = $check && $this->addScript($response);
        $suspicious = $this->weigh($this->behavior()->observe($this->ip(), $this->server(), $this->now(), $searchEngine, $check, $hasScript));
        if ($suspicious || ($decision->action === Action::Track && $decision->reason !== 'ai_allowed_url')) {
            $this->count('suspected');
        }

        return $response;
    }

    /**
     * Ask the App about a suspicious address, after the visitor has the page (Guardian and Sentinel).
     *
     * @param  list<Event>  $events
     */
    public function escalate(array $events): void
    {
        $cache = $this->site->cache();
        $signals = array_map(static fn (Event $event): array => array_filter([
            'type' => $event->type->value,
            'count' => $event->meta['count'] ?? $event->meta['distinct_paths'] ?? null,
            'window_s' => $event->meta['window_s'] ?? null,
        ], static fn (mixed $value): bool => $value !== null), $events);
        if ($cache->get(self::BREAKER) !== null) {
            $this->withoutAnswer($signals);

            return;
        }
        $api = $this->site->api();
        try {
            $verdict = $api->ipCheck($this->ip(), $this->userAgent(), $signals);
        } catch (ApiException $e) {
            if ($e->isUnreachable() || in_array($e->status, [401, 429], true)) {
                $this->withoutAnswer($signals);
                if ($e->status === 429 || $api->failures()->consecutiveFailures() >= self::BREAKER_FAILURES) {
                    $cache->put(self::BREAKER, 1, self::BREAKER_SECONDS);
                }
            }

            return;
        }
        $this->setVerdict(is_string($verdict['level'] ?? null) ? $verdict['level'] : 'low', is_string($verdict['action'] ?? null) ? $verdict['action'] : 'allow', max(60, (int) ($verdict['ttl'] ?? 3600)));
    }

    /** @param  list<array<string, mixed>>  $signals */
    private function withoutAnswer(array $signals): void
    {
        // The App cannot say: challenge a suspicious address here, but let one faint sign pass.
        if (! Suspicion::isFaint(array_map(strval(...), array_column($signals, 'type')), $this->behavior()->detection())) {
            $this->setVerdict('unknown', 'local_challenge', self::LOCAL_CHALLENGE_TTL);
        }
    }

    private function setVerdict(string $level, string $action, int $ttl): void
    {
        $this->site->cache()->put($this->key('verdict'), ['level' => $level, 'action' => $action], $ttl);
    }

    private function decide(): Decision
    {
        if ($this->decision !== null) {
            return $this->decision;
        }
        $plan = $this->site->plan();
        $settings = $this->settings();
        $verdict = $plan->hasEscalation() ? $this->site->cache()->get($this->key('verdict')) : null;
        $verdict = is_array($verdict) ? $verdict : [];
        $token = $this->request->cookies->all()[AllowToken::COOKIE] ?? null;
        $signature = $this->request->headers->get('Signature-Agent');
        $list = $this->site->listFor($this->ip());
        $this->behavior = Behavior::for($this->site, $list?->policy->detection() ?? new Detection);

        $decision = (new DecisionEngine($plan))->decide(new Context(
            ip: $this->ip(),
            userAgent: $this->userAgent(),
            hasValidAllowToken: (new AllowToken($this->site->secret()))->isValid(is_string($token) ? $token : null, $this->ip(), $this->now()),
            pendingLocalChallenge: ($verdict['action'] ?? null) === 'local_challenge',
            blockConfirmed: $settings['block_confirmed'],
            requestUri: $this->uri(),
            aiDisallowedPaths: $settings['ai_disallowed_paths'],
            aiAllowedPaths: $settings['ai_allowed_paths'],
            blockSearchEngines: $settings['block_search_engines'],
            suspiciousBehavior: $settings['behavior_check'] && $this->suspects()->has($this->ip()),
            signatureAgent: $signature ?? '',
            requestMethod: $this->request->getRealMethod(),
            aliases: $this->aliases(),
            country: $this->site->blocksCountries() ? $this->country() : null,
            blockedCountries: $settings['blocked_countries'],
        ), $list);

        // Guardian and Sentinel: the App's verdict counts for addresses the list does not know. Search
        // engines and people who solved a captcha still go through.
        if (in_array($decision->reason, ['not_listed', 'behavior'], true) && in_array($verdict['action'] ?? null, ['challenge', 'block'], true)) {
            $decision = $verdict['action'] === 'block'
                ? new Decision(Action::Block, 'escalation_'.$verdict['level'])
                : new Decision(Action::Challenge, 'escalation_'.$verdict['level'], null, null, ChallengeSource::App, 'medium');
        }

        if ($decision->action !== Action::Block && ! in_array($decision->reason, self::SETTLED, true) && $this->countsCaptchas() && $this->blockedUntil() !== null) {
            $decision = new Decision(Action::Block, self::FAILED_CAPTCHAS);
        }

        return $this->decision = $decision;
    }

    /**
     * Whether wrong captchas may close the site to this address. Not to one of the server's own network:
     * that is a proxy which does not say who called it, and every visitor would share it.
     */
    private function countsCaptchas(): bool
    {
        return $this->settings()['block_failed_captchas']
            && filter_var($this->ip(), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** The visitor's address: what Laravel says behind a proxy it trusts, or else see VisitorAddress. */
    public static function visitor(Request $request): VisitorAddress
    {
        $proxied = ! $request->isFromTrustedProxy() && config('siteinel.detect_proxy', true);

        return $proxied
            ? VisitorAddress::detect((string) $request->ip(), $request->headers->get('CF-Connecting-IP'), $request->headers->get('X-Forwarded-For'), $request->headers->get('X-Real-IP'))
            : VisitorAddress::detect((string) $request->ip(), null, null, null);
    }

    /** Looked up only on sites that block countries. */
    private function country(): ?string
    {
        $header = config('siteinel.country_header');
        // Laravel worked out the address itself when it trusts the proxy.
        $visitor = $this->request->isFromTrustedProxy() ? VisitorAddress::fromHeader('', $this->ip()) : $this->visitor;

        return VisitorCountry::find($visitor, $this->request->headers->get('CF-IPCountry'), is_string($header) && $header !== '' ? $this->request->headers->get($header) : null, CountryFile::open($this->site->countryPath()));
    }

    /** Asks the database only while the site has any block. */
    private function blockedUntil(): ?int
    {
        return $this->site->hasCaptchaBlocks($this->now()) ? $this->site->failedCaptchas()->blockedUntil($this->ip(), $this->now(), $this->visitor->claimed) : null;
    }

    /**
     * Count a wrong answer. One that came too late, or was sent twice, says nothing about the visitor.
     *
     * @return Response|null The refusal, when it was one too many.
     */
    private function wrongAnswer(string $reason): ?Response
    {
        if (! in_array($reason, ['wrong_answer', 'too_fast'], true) || ! $this->countsCaptchas()) {
            return null;
        }
        try {
            $until = $this->site->failedCaptchas()->failed($this->ip(), $this->userAgent(), $this->uri(), $this->now(), $this->visitor->claimed);
            $this->site->forgetStored();
        } catch (Throwable $e) {
            $this->site->note($e); // A wrong answer must not open the page, so the captcha is shown again.

            return null;
        }
        if ($until === null) {
            return null;
        }
        $this->noteFailedCaptchas($until);

        return $this->refuse(self::FAILED_CAPTCHAS, $until);
    }

    private function noteFailedCaptchas(int $until): void
    {
        $this->noteRefusal(EventType::ListBlock, ['failed_captchas' => FailedCaptchas::LIMIT, 'until' => $until]);
    }

    /**
     * @param  EventType::AiAgent|EventType::ListBlock  $type
     * @param  array<string, int>  $meta
     */
    private function noteRefusal(EventType $type, array $meta = []): void
    {
        try {
            $this->behavior()->refused($type, $this->ip(), $this->userAgent(), $this->uri(), $this->now(), $meta);
        } catch (Throwable $e) {
            $this->site->note($e); // A lost report must not open the site.
        }
    }

    private function count(string $kind): void
    {
        try {
            $this->site->activity()->add($kind);
        } catch (Throwable $e) {
            $this->site->note($e);
        }
    }

    /** One for each request for a page, so that the numbers add up to all of them. */
    private function countVisit(Decision $decision): void
    {
        if (! config('siteinel.count_visits', true)) {
            return;
        }
        try {
            $this->site->visits()->add(Outcome::of($decision));
        } catch (Throwable $e) {
            $this->site->note($e);
        }
    }

    private function refuse(string $reason, ?int $until = null): Response
    {
        if ($reason !== 'search_engine_blocked') {
            $this->count('blocked');
        }
        if ($this->settings()['blocked_page']) {
            return BlockedPage::response($this->request, $this->site->domain(), $this->ip(), BlockedPage::why($reason), $reason === self::FAILED_CAPTCHAS ? $until ?? $this->blockedUntil() : null);
        }

        return new Response(VisitorText::get('Access denied.', $this->language())."\n", 403, ResponseHeaders::noStore() + ['Content-Type' => 'text/plain; charset=utf-8', self::HEADER => 'block']);
    }

    private function suspects(): Suspects
    {
        return $this->site->suspects();
    }

    /**
     * Act on new signals: challenge the address from its next request on when they add up, and have the App
     * asked about it on plans with escalation.
     *
     * @param  list<Event>  $events
     */
    private function weigh(array $events): bool
    {
        $events = array_values(array_filter($events, static fn (Event $event): bool => $event->type->isSuspicious()));
        if ($events === []) {
            return false;
        }
        $cache = $this->site->cache();
        if ($this->decide()->monitor && $cache->get($this->key('verdict')) === null) {
            $this->request->attributes->set('siteinel.escalate', [$this, $events]);
        }
        if ($this->settings()['behavior_check'] && $this->behavior()->isLikelyBot($this->ip(), $events, $this->now(), $this->decide()->reason === 'listed_mid')) {
            $this->suspects()->mark($this->ip(), $this->now());
        }

        return true;
    }

    /** Paid plans get a captcha made by the App. Whatever goes wrong there, the local one is shown. */
    private function challengeFor(Decision $decision, ?string $error = null): Response
    {
        if ($decision->challengeSource !== ChallengeSource::App || ! in_array($decision->challengeLevel, ['light', 'medium', 'hard'], true)) {
            return $this->localChallenge($error);
        }
        $api = $this->site->api();
        try {
            $minted = $api->mintChallenge($this->ip(), $decision->challengeLevel);
        } catch (ApiException) {
            return $this->localChallenge($error);
        }
        $html = AppChallengeRenderer::render($minted, $this->selfUrl(), $this->site->secret(), $error, $this->language());
        if ($html === null) {
            $renderer = is_string($minted['renderer'] ?? null) ? $minted['renderer'] : 'missing';
            $api->failures()->record('challenge/render:unsupported_renderer:'.substr($renderer, 0, 64), FailureType::Other, null, 0, null);

            return $this->localChallenge($error);
        }

        return self::page($html);
    }

    private function verifyApp(string $id, string $answer, Decision $decision): Response
    {
        try {
            $result = $this->site->api()->verifyChallenge($id, $answer, $this->ip());
        } catch (ApiException $e) {
            return $e->isUnreachable() ? $this->localChallenge() : $this->challengeFor($decision, 'Please try again.');
        }
        if (($result['passed'] ?? false) !== true) {
            return $this->wrongAnswer(is_string($result['reason'] ?? null) ? $result['reason'] : '') ?? $this->challengeFor($decision, 'That was not right. Please try again.');
        }
        $this->passedCaptcha();
        $ttl = max(60, min(86400, (int) ($result['allow_ttl'] ?? AllowToken::DEFAULT_TTL)));

        return $this->pass((new AllowToken($this->site->secret()))->issue($this->ip(), $this->now(), $ttl), $ttl);
    }

    private function localChallenge(?string $error = null, bool $sound = false): Response
    {
        $service = new L0ChallengeService($this->site->secret());
        $challenge = $sound ? $service->issueSound($this->ip(), $this->nowMs) : $service->issue($this->ip(), $this->nowMs);
        if (! $sound || $error !== null) { // Asking for sound is not another challenge.
            $this->behavior()->challenge($error === null ? EventType::ChallengeServed : EventType::ChallengeRetry, $this->ip(), $this->userAgent(), $this->uri(), $this->now());
        }

        return self::page(L0Renderer::render($challenge, $this->selfUrl(), '', $error, $this->language()));
    }

    private function verifyLocal(string $token, string $answer, bool $sound): Response
    {
        $result = (new L0ChallengeService($this->site->secret()))->verify($token, $answer, $this->ip(), $this->nowMs);
        $isFirst = $this->behavior()->isFirstAnswer($this->ip(), L0ChallengeService::tokenId($token), $this->now());
        $passed = $result->passed && $result->allowToken !== null && $isFirst;
        $this->behavior()->challenge($passed ? EventType::ChallengePass : EventType::ChallengeFail, $this->ip(), $this->userAgent(), $this->uri(), $this->now());

        if (! $passed) {
            return $this->wrongAnswer($result->reason) ?? $this->localChallenge('That was not right. Please try again.', $sound);
        }
        $this->passedCaptcha();

        return $this->pass((string) $result->allowToken, AllowToken::DEFAULT_TTL);
    }

    private function passedCaptcha(): void
    {
        try {
            $this->site->failedCaptchas()->passed($this->ip(), $this->visitor->claimed);
        } catch (Throwable $e) {
            $this->site->note($e);
        }
    }

    private static function page(string $html): Response
    {
        return new Response($html, 403, ResponseHeaders::noStore() + ['Content-Type' => 'text/html; charset=utf-8', self::HEADER => 'challenge']);
    }

    private function pass(string $token, int $ttl): Response
    {
        $response = new Response('', 303, ResponseHeaders::noStore() + ['Location' => $this->selfUrl(), self::HEADER => 'pass']);
        $response->headers->setCookie(Cookie::create(AllowToken::COOKIE, $token, $this->now() + $ttl, '/', null, $this->request->isSecure(), true, false, Cookie::SAMESITE_LAX));

        return $response;
    }

    private function decoy(bool $searchEngine): ?Response
    {
        $paths = $this->site->decoys();
        $path = rtrim(PathRules::normalizePath($this->request->getPathInfo()), '/');
        $kind = array_search($path, $paths, true);
        // Only over https do browsers tell a visit from something another page embedded.
        if ($kind === false || $searchEngine || ! $this->request->isSecure() || BrowserSignals::isLedByPage($this->server())) {
            return null;
        }
        $event = $this->behavior()->honeypotHit($this->ip(), $this->userAgent(), $this->uri(), $this->now());
        if ($this->weigh($event === null ? [] : [$event])) {
            $this->count('suspected');
        }

        return Decoy::response((string) $kind, $this->request, $paths);
    }

    /** Whether the page carries the script in the end. */
    private function addScript(BaseResponse $response): bool
    {
        $content = str_contains((string) $response->headers->get('Content-Type'), 'text/html') && $this->request->getRealMethod() === 'GET' ? $response->getContent() : false;
        if (! is_string($content)) { // Not a page, or one that is streamed.
            return false;
        }
        if (str_contains($content, self::SCRIPT_MARK)) {
            return true;
        }
        $end = strripos($content, '</body>');
        if ($end === false || ! config('siteinel.inject_script', true)) {
            return false;
        }
        $original = $response instanceof Response ? $response->original : null;
        $response->setContent(substr($content, 0, $end).$this->site->script()->toHtml().substr($content, $end));
        if ($response instanceof Response) {
            $response->original = $original; // Tests and other middleware look at the view here.
        }
        $response->headers->remove('Content-Length');

        return true;
    }

    /** Whether the check script on one of our pages sent this. */
    public static function isReport(Request $request): bool
    {
        return $request->getRealMethod() === 'POST'
            && ($request->request->all()[self::REPORT_FIELD] ?? null) === '1'
            && ($request->query->all()[self::REPORT_FIELD] ?? null) === '1';
    }

    /** Another site must not be able to report its own visitors here and get them challenged. */
    private function isSameOrigin(): bool
    {
        $site = $this->request->headers->get('Sec-Fetch-Site');
        if ($site !== null) {
            return $site === 'same-origin';
        }
        $origin = $this->request->headers->get('Origin');

        return $origin !== null && preg_replace('~^https?://~', '', $origin) === $this->request->headers->get('Host');
    }

    private function key(string $what): string
    {
        return 'siteinel:'.$what.':'.substr(hash_hmac('sha256', $this->ip(), $this->site->secret()), 0, 40);
    }

    /**
     * The same page under another name: /index.php/members is /members to Laravel.
     *
     * @return list<string>
     */
    private function aliases(): array
    {
        $routed = preg_replace('~/[^/]+\.php$~', '', $this->request->getBaseUrl()).$this->request->getPathInfo();
        if (rtrim(PathRules::normalizePath($routed), '/') === rtrim(PathRules::normalizePath($this->uri()), '/')) {
            return [];
        }
        $query = $this->request->getQueryString();

        return [$routed.($query === null ? '' : '?'.$query)];
    }

    /** @return array<string, mixed> */
    private function server(): array
    {
        // Laravel knows about the proxies in front of the site; $_SERVER does not.
        return ['HTTPS' => $this->request->isSecure() ? 'on' : 'off', 'REQUEST_URI' => $this->uri(), 'REQUEST_METHOD' => $this->request->getRealMethod()] + $this->request->server->all();
    }

    /** Relative, so never the Host header. Browsers read "\" as "/": "/\host" would lead to another site. */
    private function selfUrl(): string
    {
        return preg_match('#^/(?![/\\\\])[^\\\\\x00-\x1f\x7f]*$#', $this->uri()) === 1 ? $this->uri() : '/';
    }

    private function uri(): string
    {
        return $this->request->getRequestUri();
    }

    private function ip(): string
    {
        return $this->visitor->address;
    }

    private function userAgent(): string
    {
        return (string) $this->request->headers->get('User-Agent', '');
    }

    private function language(): string
    {
        return VisitorText::negotiate($this->request->headers->get('Accept-Language'));
    }

    private function now(): int
    {
        return intdiv($this->nowMs, 1000);
    }

    /** @return array{ai_disallowed_paths: list<string>, ai_allowed_paths: list<string>, block_confirmed: bool, block_search_engines: bool, behavior_check: bool, block_failed_captchas: bool, blocked_page: bool, blocked_countries: list<string>, decoys: bool} */
    private function settings(): array
    {
        return $this->site->settings();
    }

    private function behavior(): Behavior
    {
        return $this->behavior ??= Behavior::for($this->site, new Detection);
    }
}
