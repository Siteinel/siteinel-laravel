<?php

namespace Siteinel\Laravel;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Siteinel\Core\Challenge\ResponseHeaders;
use Siteinel\Core\Support\VisitorText;

/**
 * What a refused visitor gets: why, who protects the site, and where to say that it is a mistake.
 * Programs that do not ask for HTML get the same in plain text. With its own translations, so
 * it does not depend on the host, and with nothing loaded from elsewhere.
 */
final class BlockedPage
{
    /** Why, as the appeal form of the App knows it => what the visitor reads. */
    private const REASONS = [
        'captcha' => 'There were five wrong captchas from your address. It is blocked on this site until %s.',
        'list' => 'Your address is on a list of addresses that bots use.',
        'agent' => 'Your browser or program says that it is an AI bot, and this page is closed to AI bots.',
        'search' => 'This site is closed to search engines.',
        'country' => 'This site is closed to visitors from your country.',
        'check' => 'Your visit looked like that of a bot.',
    ];

    /** @var array<string, array<string, string>> English => [language => text] */
    private const TEXT = [
        'This site is protected against AI bots by %s.' => [
            'es' => 'Este sitio está protegido contra bots de IA por %s.', 'fr' => 'Ce site est protégé contre les bots d’IA par %s.',
            'de' => 'Diese Website wird von %s vor KI-Bots geschützt.', 'pt' => 'Este site é protegido contra bots de IA por %s.',
            'it' => 'Questo sito è protetto dai bot IA da %s.', 'ja' => 'このサイトは %s により AI ボットから保護されています。',
        ],
        'There were five wrong captchas from your address. It is blocked on this site until %s.' => [
            'es' => 'Se respondieron mal cinco captchas desde tu dirección. Está bloqueada en este sitio hasta el %s.',
            'fr' => 'Cinq captchas incorrects ont été envoyés depuis votre adresse. Elle est bloquée sur ce site jusqu’au %s.',
            'de' => 'Von Ihrer Adresse kamen fünf falsche Captchas. Sie ist auf dieser Website gesperrt bis %s.',
            'pt' => 'Houve cinco captchas errados a partir do seu endereço. Ele está bloqueado neste site até %s.',
            'it' => 'Dal tuo indirizzo sono arrivati cinque captcha sbagliati. È bloccato su questo sito fino al %s.',
            'ja' => 'お使いのアドレスから captcha の誤答が 5 回ありました。このサイトでは %s までブロックされます。',
        ],
        'Your address is on a list of addresses that bots use.' => [
            'es' => 'Tu dirección está en una lista de direcciones que usan los bots.', 'fr' => 'Votre adresse figure dans une liste d’adresses utilisées par des bots.',
            'de' => 'Ihre Adresse steht auf einer Liste von Adressen, die Bots nutzen.', 'pt' => 'Seu endereço está em uma lista de endereços usados por bots.',
            'it' => 'Il tuo indirizzo è in un elenco di indirizzi usati dai bot.', 'ja' => 'お使いのアドレスは、ボットが使うアドレスのリストに載っています。',
        ],
        'Your browser or program says that it is an AI bot, and this page is closed to AI bots.' => [
            'es' => 'Tu navegador o programa dice que es un bot de IA, y esta página está cerrada a los bots de IA.',
            'fr' => 'Votre navigateur ou programme indique qu’il est un bot d’IA, et cette page est fermée aux bots d’IA.',
            'de' => 'Ihr Browser oder Programm gibt an, ein KI-Bot zu sein, und diese Seite ist für KI-Bots gesperrt.',
            'pt' => 'Seu navegador ou programa diz que é um bot de IA, e esta página está fechada para bots de IA.',
            'it' => 'Il tuo browser o programma dichiara di essere un bot IA, e questa pagina è chiusa ai bot IA.',
            'ja' => 'お使いのブラウザーまたはプログラムは AI ボットと名乗っています。このページは AI ボットには公開されていません。',
        ],
        'This site is closed to search engines.' => [
            'es' => 'Este sitio está cerrado a los buscadores.', 'fr' => 'Ce site est fermé aux moteurs de recherche.', 'de' => 'Diese Website ist für Suchmaschinen gesperrt.',
            'pt' => 'Este site está fechado para mecanismos de busca.', 'it' => 'Questo sito è chiuso ai motori di ricerca.', 'ja' => 'このサイトは検索エンジンには公開されていません。',
        ],
        'This site is closed to visitors from your country.' => [
            'es' => 'Este sitio está cerrado a las visitas desde tu país.', 'fr' => 'Ce site est fermé aux visiteurs de votre pays.', 'de' => 'Diese Website ist für Besucher aus Ihrem Land gesperrt.',
            'pt' => 'Este site está fechado para visitantes do seu país.', 'it' => 'Questo sito è chiuso ai visitatori del tuo Paese.', 'ja' => 'このサイトは、お使いの国からのアクセスには公開されていません。',
        ],
        'Your visit looked like that of a bot.' => [
            'es' => 'Tu visita parecía la de un bot.', 'fr' => 'Votre visite ressemblait à celle d’un bot.', 'de' => 'Ihr Besuch sah aus wie der eines Bots.',
            'pt' => 'Sua visita parecia a de um bot.', 'it' => 'La tua visita sembrava quella di un bot.', 'ja' => 'アクセスがボットのように見えました。',
        ],
        'Is this a mistake? Tell us, and a person will look at it.' => [
            'es' => '¿Es un error? Cuéntanoslo y una persona lo revisará.', 'fr' => 'C’est une erreur ? Dites-le-nous et une personne l’examinera.',
            'de' => 'Ist das ein Irrtum? Schreiben Sie uns, und ein Mensch sieht es sich an.', 'pt' => 'É um engano? Avise-nos e uma pessoa vai analisar.',
            'it' => 'È un errore? Scrivici e una persona lo controllerà.', 'ja' => '間違いですか？お知らせいただければ、担当者が確認します。',
        ],
        'Appeal this block' => [
            'es' => 'Apelar este bloqueo', 'fr' => 'Contester ce blocage', 'de' => 'Einspruch gegen die Sperre', 'pt' => 'Contestar este bloqueio', 'it' => 'Contesta il blocco', 'ja' => 'ブロックに異議を申し立てる',
        ],
        'Your IP address' => [
            'es' => 'Tu dirección IP', 'fr' => 'Votre adresse IP', 'de' => 'Ihre IP-Adresse', 'pt' => 'Seu endereço IP', 'it' => 'Il tuo indirizzo IP', 'ja' => 'お使いの IP アドレス',
        ],
    ];

    private const MARK = '<svg class="mark" viewBox="0 0 512 512" width="56" height="56" aria-hidden="true"><rect width="512" height="512" rx="100" fill="#1C474A"/><path d="M256 58 424 122V248C424 360 342 440 256 468 170 440 88 360 88 248V122Z" fill="#376A6F" stroke="#FFF" stroke-width="32" stroke-linejoin="round"/><g fill="#FFF"><rect x="146" y="236" width="220" height="44" rx="4"/><path d="M200 280H312L328 424H184Z"/><rect x="172" y="424" width="168" height="18"/></g><rect x="212" y="116" width="88" height="88" rx="8" fill="#F57923"/></svg>';

    private const CSS = 'body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;font-size:1rem;line-height:1.5;background:#f0f4f4;color:#1c474a;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}'
        .'main{box-sizing:border-box;background:#fff;border-top:6px solid #f57923;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.08);padding:2rem;margin:1rem;max-width:32rem;width:100%}'
        .'.mark{display:block}h1{font-size:1.6rem;line-height:1.2;margin:1.25rem 0 .5rem}p{margin:0 0 1rem;overflow-wrap:anywhere}'
        .'.by{font-weight:600}a{color:inherit}.btn{display:inline-block;background:#376a6f;color:#fff;text-decoration:none;font-weight:600;padding:.75rem 1.25rem;border-radius:8px}.btn:hover{background:#1c474a}a:focus-visible{outline:3px solid #f57923;outline-offset:2px}'
        .'hr{border:0;border-top:1px solid #d5dfdf;margin:1.5rem 0 1rem}.ip{font-size:.9rem;color:#4f6567;margin:0}'
        .'@media(prefers-color-scheme:dark){body{background:#0f2a2c;color:#f0f4f4}main{background:#1c474a}.btn{background:#fff;color:#1c474a}.btn:hover{background:#d5dfdf}hr{border-color:#4d7578}.ip{color:#d3e0e0}}';

    /** The website of Siteinel: that of the API, without the "api." in front. */
    public static function siteinelUrl(): string
    {
        $parts = parse_url((string) config('siteinel.api_base'));
        $host = (string) preg_replace('~^api\.~', '', (string) ($parts['host'] ?? ''));

        return $host === '' ? 'https://siteinel.app' : ($parts['scheme'] ?? 'https').'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** The form where somebody asks for a block to be lifted. What is empty is left out. */
    public static function appealUrl(string $site = '', string $ip = '', string $why = ''): string
    {
        $query = http_build_query(array_filter(['site' => $site, 'ip' => $ip, 'why' => $why], static fn (string $value): bool => $value !== ''), '', '&', PHP_QUERY_RFC3986);

        return self::siteinelUrl().'/appeal'.($query === '' ? '' : '?'.$query);
    }

    /** Why a Decision refused the visitor, in the words of the appeal form. */
    public static function why(string $reason): string
    {
        return match ($reason) {
            'failed_captchas' => 'captcha',
            'listed_confirmed' => 'list',
            'ai_user_agent' => 'agent',
            'search_engine_blocked' => 'search',
            'country_blocked' => 'country',
            default => 'check',
        };
    }

    /**
     * @param  string  $site  The site's own name. Without one, the host that was asked for.
     * @param  int|null  $until  End of the block, for `captcha`.
     */
    public static function response(Request $request, string $site, string $ip, string $why, ?int $until = null): Response
    {
        $lang = VisitorText::negotiate($request->headers->get('Accept-Language'));
        $site = $site !== '' ? $site : self::host($request);
        $wantsHtml = stripos((string) $request->headers->get('Accept'), 'text/html') !== false;
        $headers = ResponseHeaders::noStore() + [
            'Content-Type' => ($wantsHtml ? 'text/html' : 'text/plain').'; charset=utf-8',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
            Guard::HEADER => 'block',
        ];
        if ($wantsHtml) {
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";
        }

        return new Response($wantsHtml ? self::html($site, $ip, $why, $until, $lang) : self::text($site, $ip, $why, $until, $lang), 403, $headers);
    }

    public static function html(string $site, string $ip, string $why, ?int $until, string $lang): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = VisitorText::get('Access denied.', $lang);
        $by = sprintf($e(self::get('This site is protected against AI bots by %s.', $lang)), '<a href="'.$e(self::siteinelUrl()).'" rel="noopener noreferrer">Siteinel</a>');

        return implode("\n", array_filter([
            '<!DOCTYPE html>',
            '<html lang="'.$e($lang).'">',
            '<head>',
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '<meta name="robots" content="noindex, nofollow">',
            '<meta name="referrer" content="no-referrer">',
            '<meta name="color-scheme" content="light dark">',
            '<title>'.$e($title).'</title>',
            '<style>'.self::CSS.'</style>',
            '</head>',
            '<body>',
            '<main>',
            self::MARK,
            '<h1>'.$e($title).'</h1>',
            '<p class="by">'.$by.'</p>',
            '<p>'.$e(self::reason($why, $until, $lang)).'</p>',
            '<p>'.$e(self::get('Is this a mistake? Tell us, and a person will look at it.', $lang)).'</p>',
            '<p><a class="btn" href="'.$e(self::appealUrl($site, $ip, $why)).'" rel="noopener noreferrer nofollow">'.$e(self::get('Appeal this block', $lang)).'</a></p>',
            $ip === '' ? '' : '<hr><p class="ip">'.$e(self::get('Your IP address', $lang)).': '.$e($ip).'</p>',
            '</main>',
            '</body>',
            '</html>',
        ], static fn (string $line): bool => $line !== ''));
    }

    private static function text(string $site, string $ip, string $why, ?int $until, string $lang): string
    {
        return implode("\n", [
            VisitorText::get('Access denied.', $lang),
            sprintf(self::get('This site is protected against AI bots by %s.', $lang), 'Siteinel'),
            self::reason($why, $until, $lang),
            self::get('Is this a mistake? Tell us, and a person will look at it.', $lang).' '.self::appealUrl($site, $ip, $why),
        ])."\n";
    }

    private static function reason(string $why, ?int $until, string $lang): string
    {
        // Without the end of the block there is nothing to fill in.
        $why = $why === 'captcha' && $until === null ? 'check' : $why;

        // UTC: the time zone of the visitor is not known here.
        return str_replace('%s', gmdate('Y-m-d H:i', (int) $until).' UTC', self::get(self::REASONS[$why] ?? self::REASONS['check'], $lang));
    }

    private static function host(Request $request): string
    {
        $host = strtolower((string) preg_replace('~:\d+$~', '', (string) $request->headers->get('Host')));

        return strlen($host) <= 253 && preg_match('~^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$~', $host) === 1 ? $host : '';
    }

    private static function get(string $english, string $lang): string
    {
        return self::TEXT[$english][$lang] ?? $english;
    }

    /** @return array<string, array<string, string>> */
    public static function texts(): array
    {
        return self::TEXT;
    }
}
