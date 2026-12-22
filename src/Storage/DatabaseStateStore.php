<?php

namespace Siteinel\Laravel\Storage;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Siteinel\Core\State\StateStore;

/** Settings, account and API state, shared by every server of the site. The API secret is stored encrypted. */
final class DatabaseStateStore implements StateStore
{
    public const TABLE = 'siteinel_state';

    private const ENCRYPTED = ['siteinel.credentials'];

    public function __construct(private DatabaseManager $db, private Encrypter $encrypter, private ?string $connection) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->many([$key])[$key] ?? $default;
    }

    /**
     * Several values with one query.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed> Without the keys that have no value.
     */
    public function many(array $keys): array
    {
        $values = [];
        foreach ($this->connection()->table(self::TABLE)->whereIn('key', $keys)->pluck('value', 'key') as $key => $raw) {
            try {
                $values[(string) $key] = json_decode(in_array($key, self::ENCRYPTED, true) ? $this->encrypter->decrypt($raw, false) : $raw, true);
            } catch (DecryptException) {
                // APP_KEY was changed: as if it was never stored. The site has to connect again.
            }
        }

        return array_filter($values, static fn (mixed $value): bool => $value !== null);
    }

    public function set(string $key, mixed $value): void
    {
        $raw = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
        if (in_array($key, self::ENCRYPTED, true)) {
            $raw = $this->encrypter->encrypt($raw, false);
        }
        $this->connection()->table(self::TABLE)->upsert([['key' => $key, 'value' => $raw]], ['key'], ['value']);
    }

    public function forget(string $key): void
    {
        $this->connection()->table(self::TABLE)->where('key', $key)->delete();
    }

    public function forgetAllBut(string ...$keys): void
    {
        $this->connection()->table(self::TABLE)->whereNotIn('key', array_values($keys))->delete();
    }

    public function connection(): ConnectionInterface
    {
        return $this->db->connection($this->connection);
    }
}
