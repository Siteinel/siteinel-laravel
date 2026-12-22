<?php

namespace Siteinel\Laravel\Storage;

use Illuminate\Database\ConnectionInterface;
use Siteinel\Core\Ip\Cidr;
use Siteinel\Core\Ip\IpAddress;
use Siteinel\Core\IpList\IpList;
use Siteinel\Core\IpList\ListStore;

/**
 * The IP list, one row per network, so a visitor costs one small indexed query however long the list is.
 * Until the App delivers a list, the one that comes with the package is used.
 */
final class DatabaseListStore implements ListStore
{
    public const HEADER = 'siteinel.list';

    private const TABLE = 'siteinel_ranges';

    public function __construct(private DatabaseStateStore $state, private string $bundledFile) {}

    /** The delivered list. The bundled one is left out: the App must not take it for one of its own. */
    public function load(): ?array
    {
        $header = $this->header();
        if ($header === null || ($header['bundled'] ?? false) === true) {
            return null;
        }
        $list = ['block' => [], 'allow' => []];
        foreach ($this->db()->table(self::TABLE)->orderBy('id')->cursor() as $row) {
            $list[$row->kind][] = json_decode($row->entry, true);
        }

        return $this->complete($header, $list);
    }

    public function save(array $list): void
    {
        $this->write($list, false);
    }

    /**
     * The list reduced to the entries that cover $ip, with the policy and all agent names.
     *
     * @param  array<string, mixed>|null  $header  When it was read already.
     */
    public function forIp(string $ip, ?array $header = null): ?IpList
    {
        $header ??= $this->header();
        if ($header === null) {
            $this->importBundled();
            $header = $this->header();
        }

        return $header === null ? null : IpList::fromArray($this->complete($header, $this->covering($header, $ip)));
    }

    /** Bring in the list of this package version, unless the App delivered one or it is there already. */
    public function importBundled(): void
    {
        $header = $this->header();
        if ($header !== null && ($header['bundled'] ?? false) !== true) {
            return;
        }
        $list = json_decode((string) file_get_contents($this->bundledFile), true);
        if (is_array($list) && ($header['version'] ?? null) !== $list['version']) {
            $this->write($list, true);
        }
    }

    public function clear(): void
    {
        $this->db()->transaction(function (): void {
            $this->db()->table(self::TABLE)->delete();
            $this->state->forget(self::HEADER);
        });
    }

    /** @return array<string, mixed>|null Version, scope, policy and agent names, without the networks. */
    public function header(): ?array
    {
        $header = $this->state->get(self::HEADER);

        return is_array($header) ? $header : null;
    }

    /** @param  array<string, mixed>  $list */
    private function write(array $list, bool $bundled): void
    {
        $rows = [];
        $prefixes = [4 => [], 6 => []];
        foreach (['block', 'allow'] as $kind) {
            foreach ($list[$kind] ?? [] as $entry) {
                $cidr = Cidr::parse((string) $entry['cidr']);
                $prefixes[$cidr->version][$cidr->prefix] = true;
                $rows[] = ['kind' => $kind, 'network' => bin2hex($cidr->network), 'prefix' => $cidr->prefix, 'entry' => (string) json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)];
            }
        }
        $header = array_diff_key($list, ['block' => true, 'allow' => true]) + [
            'bundled' => $bundled,
            'counts' => ['block' => count($list['block'] ?? []), 'allow' => count($list['allow'] ?? [])],
            // The lengths in use, so a lookup asks only for networks that can exist.
            'prefixes' => array_map(array_keys(...), $prefixes),
        ];
        $this->db()->transaction(function () use ($rows, $header): void {
            // The header first: its row makes a second writer wait until this one is done.
            $this->state->set(self::HEADER, $header);
            $this->db()->table(self::TABLE)->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                $this->db()->table(self::TABLE)->insert($chunk);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $header
     * @return array{block: list<mixed>, allow: list<mixed>}
     */
    private function covering(array $header, string $ip): array
    {
        $found = ['block' => [], 'allow' => []];
        $address = IpAddress::tryParse($ip);
        $networks = [];
        foreach ($address === null ? [] : ($header['prefixes'][$address->version] ?? []) as $prefix) {
            $networks[bin2hex(Cidr::mask($address->packed, (int) $prefix)).'/'.$prefix] = bin2hex(Cidr::mask($address->packed, (int) $prefix));
        }
        if ($networks === []) {
            return $found;
        }
        foreach ($this->db()->table(self::TABLE)->whereIn('network', array_values(array_unique($networks)))->get() as $row) {
            if (isset($networks[$row->network.'/'.$row->prefix])) {
                $found[$row->kind === 'allow' ? 'allow' : 'block'][] = json_decode($row->entry, true);
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $networks
     * @return array<string, mixed>
     */
    private function complete(array $header, array $networks): array
    {
        return array_diff_key($header, ['bundled' => true, 'counts' => true, 'prefixes' => true]) + $networks;
    }

    private function db(): ConnectionInterface
    {
        return $this->state->connection();
    }
}
