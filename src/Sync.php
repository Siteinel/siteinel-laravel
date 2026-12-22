<?php

namespace Siteinel\Laravel;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Siteinel\Core\Api\ApiException;
use Siteinel\Core\Api\RetrySchedule;
use Siteinel\Core\Behavior\Detection;
use Siteinel\Core\Country\CountryFile;
use Siteinel\Core\Country\CountryUpdater;
use Siteinel\Core\IpList\ApplyOutcome;
use Siteinel\Core\IpList\IpListUpdater;
use Siteinel\Core\Signing\AppKeyAnnouncement;
use Siteinel\Core\Signing\ArrayPublicKeyResolver;
use Siteinel\Core\Signing\PushVerifier;
use Siteinel\Laravel\Storage\CacheNonceStore;
use Siteinel\Laravel\Storage\DatabaseListStore;
use Siteinel\Laravel\Storage\DatabaseStateStore;
use Siteinel\Laravel\Storage\FailedCaptchas;

/** Everything between this site and the Siteinel App that no visitor waits for. */
final class Sync
{
    private const FAILURES = 'siteinel.report_failures';

    public function __construct(private Siteinel $site, private DatabaseStateStore $state, private DatabaseListStore $lists) {}

    /**
     * Connect with a one-time setup code, then fetch the account and its list.
     *
     * @throws ApiException when the App refuses the code or cannot be reached
     */
    public function connect(string $code): void
    {
        $code = self::setupCode($code) ?? throw new InvalidArgumentException('That is not a setup code. It looks like BCDF-2345.');
        $api = $this->site->api();
        $result = $api->handshake($code, $this->pushUrl());
        $this->state->forget(Siteinel::STATUS);
        $this->lists->clear(); // It may come from another account.
        $this->site->put(Siteinel::ACCOUNT, [
            'domain' => is_string($result['domain'] ?? null) ? $result['domain'] : $this->site->domain(),
            'domain_id' => is_string($result['domain_id'] ?? null) ? $result['domain_id'] : null,
            'plan' => is_string($result['plan'] ?? null) ? $result['plan'] : 'free_account',
            'egress_ips' => self::strings($result['egress_ips'] ?? []),
        ]);
        if (is_string($result['app_key_id'] ?? null) && is_string($result['app_public_key'] ?? null)) {
            $this->state->set(Siteinel::APP_KEYS, [$result['app_key_id'] => $result['app_public_key']]);
        }
        $this->refreshAccount();
        $this->pullList(true);
    }

    /** Letters and digits, as typed: "bcdf-2345" is fine. */
    public static function setupCode(string $input): ?string
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $input));

        return preg_match('/^[A-Z0-9]{6,12}$/', $code) === 1 ? $code : null;
    }

    /** Forget the account. Protection goes on with the list that comes with the package. */
    public function disconnect(): void
    {
        $this->state->forgetAllBut(Siteinel::SETTINGS, FailedCaptchas::LAST_UNTIL);
        $this->lists->clear();
        $this->site->forgetStored();
    }

    /** The hourly run: the account once a day, the list when it is due. */
    public function run(): ?string
    {
        $this->site->forgetStored();
        if (! $this->site->connected()) {
            $this->lists->importBundled(); // A newer package comes with a newer list.
            $this->site->forgetStored();

            return null;
        }
        if ((int) ($this->site->stored(Siteinel::STATUS)['account_at'] ?? 0) < $this->now() - 86400) {
            $this->refreshAccount();
        }

        return $this->pullList();
    }

    public function refreshAccount(): bool
    {
        try {
            $account = $this->site->api()->account();
        } catch (ApiException $e) {
            $this->site->record(['last_error' => self::describe($e), 'last_error_at' => $this->now()]);

            return false;
        }
        $this->applyAccount($account);

        return true;
    }

    /**
     * @param  bool  $force  Also when it is not due.
     * @return string|null applied, not_modified, stale, bad_signature, invalid, needs_full_list or error; null when not due.
     */
    public function pullList(bool $force = false): ?string
    {
        if (! $force && ! $this->listIsDue()) {
            return null;
        }
        $api = $this->site->api();
        $held = $this->lists->header();
        $held = $held === null || $held['bundled'] ? null : $held;
        try {
            $artifact = $api->ipList($held['version'] ?? null, $held['scope'] ?? null);
            $outcome = $artifact === null ? 'not_modified' : $this->applyList($artifact);
            if ($outcome === 'needs_full_list') {
                $artifact = $api->ipList(null);
                $outcome = $artifact === null ? 'not_modified' : $this->applyList($artifact);
            }
        } catch (ApiException $e) {
            $this->site->record(['last_error' => self::describe($e), 'last_error_at' => $this->now(), 'last_pull_attempt_at' => $this->now()]);

            return 'error';
        }
        $this->site->record(['last_pull_at' => $this->now(), 'last_pull_attempt_at' => $this->now(), 'last_pull_outcome' => $outcome]);

        return $outcome;
    }

    /** Send the behavior events when due. @return string|null sent or failed; null when nothing was due. */
    public function report(): ?string
    {
        if (! $this->site->connected()) {
            return null;
        }
        $now = $this->now();
        $failures = $this->state->get(self::FAILURES, ['count' => 0, 'last' => 0]);
        if ($failures['count'] > 0 && $now < RetrySchedule::nextAttemptAt($failures['last'], $failures['count'])) {
            return null;
        }
        $behavior = Behavior::for($this->site, new Detection);
        $batch = $behavior->takeBatch($now);
        if ($batch === null) {
            return null;
        }
        try {
            $result = $this->site->api()->behaviorEvents($batch['events']);
        } catch (ApiException $e) {
            $behavior->returnBatch($batch, $e->status !== 400); // A batch refused as invalid would be refused again.
            $this->state->set(self::FAILURES, ['count' => $failures['count'] + 1, 'last' => $now]);
            $this->site->record(['last_report_error' => self::describe($e)]);

            return 'failed';
        }
        $this->state->forget(self::FAILURES);
        $this->site->record(['last_report_at' => $now, 'last_report_accepted' => (int) ($result['accepted'] ?? 0), 'last_report_error' => null]);

        return 'sent';
    }

    /** Move the numbers of hours that are over from the cache to the database, where the settings screens find 30 days. */
    public function keepVisits(): void
    {
        $hour = intdiv($this->now(), 3600);
        $from = (int) ($this->site->stored(Siteinel::STATUS)['visits_kept_to'] ?? 0);
        if ($from >= $hour || ! config('siteinel.count_visits', true)) {
            return;
        }
        $this->site->record(['visits_kept_to' => $hour]); // First, so that no hour is ever counted twice.
        foreach ($this->site->visits()->hours($from * 3600) as $row) {
            if ($row['hour'] < gmdate('Y-m-d\TH:00:00\Z', $hour * 3600)) {
                $this->site->activity()->addVisits(substr($row['hour'], 0, 10), $row['counts']);
            }
        }
    }

    /** Send the numbers of all visits: hourly on paid plans, else once a day. @return string|null sent or failed; null when it was not due. */
    public function sendVisits(): ?string
    {
        if (! $this->site->connected() || ! config('siteinel.count_visits', true)) {
            return null;
        }
        $status = $this->site->stored(Siteinel::STATUS);
        [$now, $sent, $tried] = [$this->now(), (int) ($status['visits_sent_at'] ?? 0), (int) ($status['visits_tried_at'] ?? 0)];
        if (max($sent, $tried) > $now - ($this->site->plan()->batchesReportsDaily() && $sent >= $tried ? 86400 : 3600)) {
            return null;
        }
        $hours = $this->site->visits()->hours($sent); // The hour of the last report again: it was not over.
        if ($hours !== []) {
            try {
                $this->site->api()->visits($hours);
            } catch (ApiException) {
                $this->site->record(['visits_tried_at' => $now]); // An older App does not know this. Nothing else depends on it.

                return 'failed';
            }
        }
        $this->site->record(['visits_sent_at' => $now, 'visits_tried_at' => $now]);

        return 'sent';
    }

    /** Fetch the country file for this server, when the site needs it. @return string|null updated, current or failed; null when it is not needed. */
    public function pullCountries(): ?string
    {
        $this->site->forgetStored();
        $path = $this->site->countryPath();
        if (! $this->site->connected() || ! $this->site->plan()->hasCountryFile()) {
            is_file($path) && @unlink($path); // It came with a paid plan, and nobody would update it.

            return null;
        }
        if (! $this->site->blocksCountries()) {
            return null;
        }
        $have = CountryFile::open($path)?->version;
        if ($have !== null && filemtime($path) > $this->now() - 86400) {
            return 'current'; // Asked today.
        }
        try {
            $artifact = $this->site->api()->countries($have);
        } catch (ApiException) {
            return 'failed';
        }
        if ($artifact === null) {
            touch($path);

            return 'current';
        }

        return CountryUpdater::apply($artifact, $this->appKeys(), $path) ? 'updated' : 'failed';
    }

    /**
     * Ask the App for a push to this site (paid plans).
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function testPush(): array
    {
        return $this->site->api()->pushTest($this->pushUrl());
    }

    /**
     * Check and apply one push.
     *
     * @param  array<string, string>  $headers
     * @param  string  $path  As it was requested, and signed.
     * @return array{int, array<string, mixed>} Status and body, as the App's sender expects them.
     */
    public function receive(string $method, string $path, array $headers, string $body): array
    {
        $payload = json_decode($body, true);
        if (! is_array($payload) || ! is_string($payload['type'] ?? null)) {
            return [400, ['error' => 'invalid_request']];
        }
        if (! $this->site->connected()) {
            return [401, ['error' => 'invalid_signature', 'reason' => 'not_connected']];
        }
        $verifier = new PushVerifier($this->appKeys(), new CacheNonceStore($this->site->cache()), $this->site->domain());
        $verified = $verifier->verify($headers, $method, $path, $body, is_string($payload['domain'] ?? null) ? $payload['domain'] : '');
        if (! $verified->valid) {
            return [401, ['error' => 'invalid_signature', 'reason' => $verified->error?->value]];
        }
        // Two accounts can hold the same hostname: only the one this site is connected to may change it.
        $connected = $this->site->account()['domain_id'] ?? null;
        if (isset($payload['domain_id']) && $connected !== null && $payload['domain_id'] !== $connected) {
            return [403, ['error' => 'other_account']];
        }
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $result = match ($payload['type']) {
            'ip_list' => $this->pushedList($data),
            'plan' => $this->pushedPlan($data),
            'key_rotation' => $this->pushedKey($data),
            'egress_ips' => $this->pushedEgressIps($data),
            'policy' => $this->pullSoon(), // It comes with the next list.
            'captcha_reset' => $this->pushedCaptchaReset($data),
            'test' => [200, ['ok' => true, 'test_id' => $data['test_id'] ?? null]],
            default => [400, ['error' => 'unknown_type']],
        };
        if ($result[0] < 300 || $result[0] === 409) {
            $this->site->record(['last_push_at' => $this->now(), 'last_push_type' => $payload['type']]);
        }

        return $result;
    }

    public function pushUrl(): string
    {
        return 'https://'.$this->site->domain().rtrim((string) parse_url((string) config('app.url'), PHP_URL_PATH), '/').'/'.Siteinel::PUSH_PATH;
    }

    /** @param  array<string, mixed>  $account */
    private function applyAccount(array $account): void
    {
        $known = array_intersect_key($account, array_flip(['plan', 'status', 'cadence', 'list_scope', 'features', 'ends_at', 'next_list_due_at']));
        $this->site->forgetStored();
        $this->site->put(Siteinel::ACCOUNT, array_merge($this->site->account(), $known));
        $this->site->record(['account_at' => $this->now(), 'last_error' => null]);

        // A plan change comes with another list: fetch it now, not when the next update is due.
        $held = $this->lists->header();
        if ($held !== null && ! $held['bundled'] && is_string($account['list_scope'] ?? null) && $account['list_scope'] !== $held['scope']) {
            $this->pullSoon();
        }
    }

    /** @param  array<string, mixed>  $artifact */
    private function applyList(array $artifact): string
    {
        $apply = fn (): ApplyOutcome => (new IpListUpdater($this->lists, $this->appKeys()))->apply($artifact);
        $store = $this->site->cache()->getStore();
        // One at a time: a push and a pull must not both pass the version check.
        /** @var ApplyOutcome $outcome */
        $outcome = $store instanceof LockProvider ? $store->lock('siteinel:list', 60)->block(20, $apply) : $apply();
        $this->site->forgetStored();

        return match ($outcome) {
            ApplyOutcome::Applied => 'applied',
            ApplyOutcome::Stale => 'stale',
            ApplyOutcome::BadSignature => 'bad_signature',
            ApplyOutcome::Invalid => 'invalid',
            ApplyOutcome::NeedsFullList => 'needs_full_list',
        };
    }

    /**
     * @param  array<string, mixed>  $artifact
     * @return array{int, array<string, mixed>}
     */
    private function pushedList(array $artifact): array
    {
        $outcome = $this->applyList($artifact);
        if ($outcome === 'needs_full_list') {
            $this->pullSoon();
        }

        return match ($outcome) {
            'applied' => [200, ['ok' => true, 'list_version' => $this->lists->header()['version'] ?? null]],
            'stale' => [409, ['error' => 'stale_version']],
            'needs_full_list' => [409, ['error' => 'needs_full_list']],
            'bad_signature' => [400, ['error' => 'invalid_signature', 'reason' => 'artifact']],
            default => [400, ['error' => 'invalid_request']],
        };
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array{int, array<string, mixed>}
     */
    private function pushedPlan(array $account): array
    {
        if (! is_string($account['plan'] ?? null)) {
            return [400, ['error' => 'invalid_request']];
        }
        $this->applyAccount($account);

        return [200, ['ok' => true]];
    }

    /**
     * A new App key counts only when a key we already trust has signed it.
     *
     * @param  array<string, mixed>  $data
     * @return array{int, array<string, mixed>}
     */
    private function pushedKey(array $data): array
    {
        $announced = is_array($data['app_key_announce'] ?? null) ? AppKeyAnnouncement::fromArray($data['app_key_announce']) : null;
        $keys = $this->keyMap();
        $previous = $announced === null ? null : ($keys[$announced->previousKeyId] ?? null);
        if ($announced === null || $previous === null || ! $announced->verifiedBy($previous)) {
            return [400, ['error' => 'invalid_key_announcement']];
        }
        $this->state->set(Siteinel::APP_KEYS, [$announced->keyId => $announced->publicKey] + $keys);

        return [200, ['ok' => true, 'app_key_id' => $announced->keyId]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{int, array<string, mixed>}
     */
    private function pushedEgressIps(array $data): array
    {
        $this->site->put(Siteinel::ACCOUNT, ['egress_ips' => self::strings($data['egress_ips'] ?? [])] + $this->site->account());

        return [200, ['ok' => true]];
    }

    /**
     * The Siteinel team saw that somebody who is blocked for wrong captchas is a person.
     *
     * @param  array<string, mixed>  $data
     * @return array{int, array<string, mixed>}
     */
    private function pushedCaptchaReset(array $data): array
    {
        if (! is_string($data['ip'] ?? null) || ! is_int($data['at'] ?? null)) {
            return [400, ['error' => 'invalid_request']];
        }
        try {
            $this->site->resetAddress($data['ip'], min($data['at'], $this->now()));
        } catch (InvalidArgumentException) {
            return [400, ['error' => 'invalid_request']];
        }

        return [200, ['ok' => true]];
    }

    /** @return array{int, array<string, mixed>} */
    private function pullSoon(): array
    {
        $this->site->record(['pull_now' => true]);

        return [200, ['ok' => true]];
    }

    private function listIsDue(): bool
    {
        $status = $this->site->stored(Siteinel::STATUS);
        if (($status['pull_now'] ?? false) === true) {
            $this->site->record(['pull_now' => false]);

            return true;
        }
        $attempt = (int) ($status['last_pull_attempt_at'] ?? 0);
        $due = $this->site->account()['next_list_due_at'] ?? null;
        $due = is_string($due) ? strtotime($due) : false;

        return $due === false ? $attempt < $this->now() - 86400 : $this->now() >= $due && $attempt < $this->now() - 3500;
    }

    /** Whether a push asked for a pull. Checked every minute. */
    public function pullWasAsked(): bool
    {
        return $this->site->connected() && ($this->site->stored(Siteinel::STATUS)['pull_now'] ?? false) === true;
    }

    private function appKeys(): ArrayPublicKeyResolver
    {
        return new ArrayPublicKeyResolver($this->keyMap());
    }

    /** @return array<string, string> */
    private function keyMap(): array
    {
        $keys = $this->state->get(Siteinel::APP_KEYS, []);

        return is_array($keys) ? array_filter($keys, is_string(...)) : [];
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    private static function describe(ApiException $e): string
    {
        return $e->status > 0 ? $e->getMessage().' (HTTP '.$e->status.')' : $e->getMessage();
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
