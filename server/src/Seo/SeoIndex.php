<?php

namespace App\Seo;

use App\Geo\CountryDatabase;
use App\ServerList\ServerCategories;
use App\ServerList\ServerListPublisher;
use App\ServerList\ServerPopulationHistory;
use App\ServerList\Utf8Text;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Компактный снимок серверов для страниц под поисковики: мониторинг, карты, режимы, страница сервера.
 *
 * Снимок хранится как данные. Компиляция большого массива PHP при холодном OPcache
 * превышала лимит памяти PHP-FPM. Имена серверов могут содержать произвольные байты.
 * Пересобирается после каждого обновления списка (cron раз в 2 минуты).
 */
final class SeoIndex
{
    private const FILE = 'seo-index.bin';
    /** Моды храним, пока страница сервера в индексе: список модов — её основное содержание. */
    private const MAX_MODS = 80;

    /**
     * Сервер пропал из списка (выключен, сбой DZSA или его спрятали пустым) — страница остаётся 14 дней,
     * первые 7 из них в индексе: ночная пауза не должна превращать страницу в 404 и стирать позиции в Google
     * (24.10 из 2618 адресов sitemap в индексе было 65, а страницы с показами отдавали 404).
     */
    public const RETAIN_SECONDS = 14 * 86400;
    public const INDEX_OFFLINE_SECONDS = 7 * 86400;

    /** Подборка считается изменённой, когда сменилась хотя бы такая доля её серверов. */
    private const COLLECTION_CHANGE_SHARE = 0.1;

    /** Карты, у которых ключ не совпадает с привычным названием в адресе. */
    private const MAP_SLUGS = ['chernarusplus' => 'chernarus', 'enoch' => 'livonia', 'deerisle' => 'deer-isle', 'takistanplus' => 'takistan'];

    private ?array $loaded = null;

    public function __construct(
        private readonly string $directory,
        private readonly ServerCategories $categories,
    ) {
    }

    /** @param list<array> $servers видимые серверы из ответа лаунчерам, уже отсортированы по онлайну */
    public function write(array $servers, array $populationSummary, int $updatedAt): void
    {
        $entries = [];
        $previous = $this->read();
        // Названия модов повторяются у сотен серверов (CF, Community Online Tools…) — храним их один раз.
        $modNames = [];
        foreach ($servers as $server) {
            $ip = (string) ($server['ip'] ?? '');
            $queryPort = (int) ($server['queryPort'] ?? $server['port'] ?? 0);
            if ($ip === '' || $queryPort <= 0) {
                continue;
            }
            $slug = self::serverSlug($ip, $queryPort);
            if (isset($entries[$slug])) {
                continue;
            }
            $name = Utf8Text::clean((string) ($server['displayName'] ?? $server['name'] ?? ''));
            $players = (int) ($server['players'] ?? 0);
            $population = $populationSummary['servers'][ServerPopulationHistory::key($server)] ?? null;
            $categories = $this->categories->classify($server);
            $old = $previous['servers'][$slug] ?? null;
            // Последний раз, когда страница стоила индексации: пустая ночь не должна закрывать её сразу.
            $livelyAt = $players > 0 || ($population['average'] ?? 0) >= 1
                ? $updatedAt
                : ($old === null ? 0 : self::livelyAt($old, $previous['updatedAt']));
            $mods = [];
            if ($updatedAt - $livelyAt <= self::INDEX_OFFLINE_SECONDS) {
                foreach (array_slice($server['modIds'] ?? [], 0, self::MAX_MODS) as $i => $id) {
                    $mods[] = $id = (string) $id;
                    $modNames[$id] ??= (string) ($server['mods'][$i] ?? "Workshop {$id}");
                }
            }
            $mapName = (string) ($server['mapName'] ?? $server['map'] ?? 'Chernarus');

            $entries[$slug] = [
                'slug' => $slug,
                'name' => $name !== '' ? $name : 'Без названия',
                'short' => ServerListPublisher::shortName($name) ?: $name,
                'ip' => $ip,
                'gamePort' => (int) ($server['gamePort'] ?? $server['port'] ?? $queryPort),
                'queryPort' => $queryPort,
                'map' => self::mapSlug((string) ($server['map'] ?? ''), $mapName),
                'mapName' => $mapName,
                'players' => $players,
                'maxPlayers' => (int) ($server['maxPlayers'] ?? 0),
                'version' => (string) ($server['version'] ?? ''),
                'perspective' => (string) ($server['perspective'] ?? ''),
                'password' => (bool) ($server['password'] ?? false),
                'sponsor' => (bool) ($server['sponsor'] ?? false),
                'countryCode' => CountryDatabase::code((string) ($server['country'] ?? '')),
                'country' => CountryDatabase::name((string) ($server['country'] ?? '')),
                'time' => (string) ($server['serverTime'] ?? ''),
                'modCount' => count($server['modIds'] ?? []),
                'mods' => $mods,
                'modes' => $categories['modes'],
                'style' => $categories['style'],
                'hardcore' => $categories['hardcore'],
                'population' => $population === null ? null : array_intersect_key($population,
                    array_flip(['ready', 'average', 'activePercent', 'day', 'night', 'dayAverage', 'nightAverage', 'coverage'])),
                'lastSeen' => $updatedAt,
                'livelyAt' => $livelyAt,
            ];
            $entries[$slug]['changedAt'] = $old !== null && self::fingerprint($old) === self::fingerprint($entries[$slug])
                ? (int) ($old['changedAt'] ?? $previous['updatedAt'])
                : $updatedAt;
        }

        foreach ($previous['servers'] as $slug => $old) {
            $lastSeen = (int) ($old['lastSeen'] ?? $previous['updatedAt']);
            if (isset($entries[$slug]) || $updatedAt - $lastSeen > self::RETAIN_SECONDS) {
                continue;
            }
            foreach ($old['mods'] as $id) {
                $modNames[$id] ??= $previous['modNames'][$id] ?? "Workshop {$id}";
            }
            $entries[$slug] = ['players' => 0, 'offline' => true, 'lastSeen' => $lastSeen,
                'livelyAt' => self::livelyAt($old, $previous['updatedAt']),
                'changedAt' => (int) ($old['changedAt'] ?? $previous['updatedAt'])] + $old;
        }

        // Порядок «по онлайну» без учёта рекламы: страницы для поиска показывают живые серверы.
        uasort($entries, static fn (array $a, array $b) => $b['players'] <=> $a['players'] ?: strcmp($a['name'], $b['name']));

        (new Filesystem())->dumpFile(
            $this->directory . '/' . self::FILE,
            serialize(['updatedAt' => $updatedAt, 'modNames' => $modNames, 'servers' => $entries,
                'collections' => $this->collections($entries, $previous['collections'] ?? [], $updatedAt)]),
        );
        $this->loaded = null;
    }

    /** @return array{updatedAt: int, servers: array<string, array>} */
    public function read(): array
    {
        if ($this->loaded === null) {
            $path = $this->directory . '/' . self::FILE;
            $data = is_file($path)
                ? unserialize(file_get_contents($path), ['allowed_classes' => false, 'max_depth' => 32])
                : null;
            $this->loaded = is_array($data) ? $data : ['updatedAt' => 0, 'modNames' => [], 'servers' => []];
            foreach ($this->loaded['servers'] as $slug => $server) {
                $this->loaded['servers'][$slug]['name'] = Utf8Text::clean((string) ($server['name'] ?? '')) ?: 'Без названия';
                $this->loaded['servers'][$slug]['short'] = Utf8Text::clean((string) ($server['short'] ?? '')) ?: $this->loaded['servers'][$slug]['name'];
            }
        }

        return $this->loaded;
    }

    /** Сервер с модами в виде [id, название] для страницы. */
    public function server(string $slug): ?array
    {
        $index = $this->read();
        $server = $index['servers'][$slug] ?? null;
        if ($server !== null) {
            $server['mods'] = array_map(static fn (string $id) => [$id, $index['modNames'][$id] ?? "Workshop {$id}"], $server['mods']);
        }

        return $server;
    }

    /** Серверы в сети (без удержанных пропавших). @param callable(array): bool $filter @return list<array> */
    public function servers(callable $filter): array
    {
        return array_values(array_filter($this->read()['servers'], static fn (array $server) => !($server['offline'] ?? false) && $filter($server)));
    }

    /**
     * Карты с серверами в сети. `retained` — пропавшие серверы карты, чьи страницы ещё в индексе:
     * карта без серверов в сети, но с такими страницами, остаётся доступной, иначе ссылки с карточек вели бы на 404.
     *
     * @return array<string, array{slug: string, name: string, servers: int, players: int, retained: int}> по убыванию числа серверов
     */
    public function maps(): array
    {
        $maps = [];
        foreach ($this->servers(static fn () => true) as $server) {
            $map = &$maps[$server['map']];
            $map ??= ['slug' => $server['map'], 'name' => $server['mapName'], 'servers' => 0, 'players' => 0, 'retained' => 0];
            $map['servers']++;
            $map['players'] += $server['players'];
            unset($map);
        }
        foreach ($this->retainedIndexable() as $server) {
            $map = &$maps[$server['map']];
            $map ??= ['slug' => $server['map'], 'name' => $server['mapName'], 'servers' => 0, 'players' => 0, 'retained' => 0];
            $map['retained']++;
            unset($map);
        }
        uasort($maps, static fn (array $a, array $b) => $b['servers'] <=> $a['servers']);

        return $maps;
    }

    /**
     * Страница сервера стоит индексации, если на нём играют или играли в последние 7 дней.
     * Правило одно для пустого и пропавшего сервера: раньше пустой закрывался сразу, а затем
     * пропадал из списка уже закрытым, и страницы из индекса Google за ночь получали noindex.
     */
    public static function isIndexable(array $server): bool
    {
        if (!($server['offline'] ?? false) && self::lively($server)) {
            return true;
        }

        return time() - self::livelyAt($server, (int) ($server['lastSeen'] ?? 0)) <= self::INDEX_OFFLINE_SECONDS;
    }

    /**
     * Пропавшие серверы, чьи страницы ещё в индексе. В списках живых серверов их нет,
     * поэтому без отдельной ссылки страница доступна только из sitemap.
     *
     * @return list<array>
     */
    public function retainedIndexable(?string $map = null): array
    {
        $retained = array_filter($this->read()['servers'], static fn (array $server) => ($server['offline'] ?? false)
            && ($map === null || $server['map'] === $map) && self::isIndexable($server));
        usort($retained, static fn (array $a, array $b) => $b['lastSeen'] <=> $a['lastSeen'] ?: strcmp($a['name'], $b['name']));

        return $retained;
    }

    /** Когда содержание подборки (all, mode:pve, map:namalsk) заметно менялось в последний раз. */
    public function collectionChangedAt(string $key): ?int
    {
        $index = $this->read();

        return ($index['collections'][$key]['changedAt'] ?? $index['updatedAt']) ?: null;
    }

    /**
     * Отпечаток содержания карточки. Онлайн и отсутствие в списке сюда не входят: это состояние, а не содержание.
     * Место «offline» оставлено постоянным, чтобы отпечатки уже отправленных в IndexNow карточек не сменились разом.
     */
    public static function fingerprint(array $server): string
    {
        return hash('sha256', json_encode([
            $server['name'] ?? '',
            $server['map'] ?? '',
            $server['modes'] ?? [],
            $server['modCount'] ?? 0,
            $server['mods'] ?? [],
            $server['version'] ?? '',
            $server['password'] ?? false,
            $server['countryCode'] ?? $server['country'] ?? '',
            false,
            $server['perspective'] ?? '',
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /**
     * Состав подборок меняется с каждым снимком, поэтому дата сдвигается, только когда от состава
     * на прошлую дату отличается не меньше 10% серверов. Состав хранится контрольными суммами адресов.
     *
     * @param array<string, array> $entries
     * @param array<string, array{changedAt: int, size: int, members: string}> $previous
     * @return array<string, array{changedAt: int, size: int, members: string}>
     */
    private function collections(array $entries, array $previous, int $updatedAt): array
    {
        $members = [];
        $modes = array_keys(MonitoringPages::modes());
        foreach ($entries as $slug => $server) {
            if ($server['offline'] ?? false) {
                continue;
            }
            $id = crc32((string) $slug);
            $members['all'][$id] = true;
        }
        foreach ($entries as $slug => $server) {
            if (($server['offline'] ?? false) && self::isIndexable($server)) {
                $members['retained'][crc32((string) $slug)] = true;
            }
        }
        foreach ($entries as $slug => $server) {
            if ($server['offline'] ?? false) {
                continue;
            }
            $id = crc32((string) $slug);
            $members['map:' . $server['map']][$id] = true;
            foreach ($modes as $mode) {
                if (MonitoringPages::matchesMode((string) $mode, $server)) {
                    $members['mode:' . $mode][$id] = true;
                }
            }
        }

        $collections = [];
        foreach ($members as $key => $ids) {
            $old = $previous[$key] ?? null;
            if ($old !== null) {
                $before = array_fill_keys(unpack('V*', $old['members']) ?: [], true);
                $moved = count(array_diff_key($ids, $before)) + count(array_diff_key($before, $ids));
                if ($moved < max(1, $old['size'] * self::COLLECTION_CHANGE_SHARE)) {
                    $collections[$key] = $old;
                    continue;
                }
            }
            $collections[$key] = ['changedAt' => $updatedAt, 'size' => count($ids), 'members' => pack('V*', ...array_keys($ids))];
        }

        return $collections;
    }

    /** Снимки до появления livelyAt хранили только wasIndexable и текущий онлайн. */
    private static function livelyAt(array $server, int $fallback): int
    {
        if (isset($server['livelyAt'])) {
            return (int) $server['livelyAt'];
        }

        return ($server['wasIndexable'] ?? self::lively($server)) ? (int) ($server['lastSeen'] ?? $fallback) : 0;
    }

    private static function lively(array $server): bool
    {
        return $server['players'] > 0 || ($server['population']['average'] ?? 0) >= 1;
    }

    public static function serverSlug(string $ip, int $queryPort): string
    {
        return $ip . '-' . $queryPort;
    }

    public static function mapSlug(string $mapKey, string $mapName): string
    {
        return self::MAP_SLUGS[$mapKey] ?? trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($mapName)), '-') ?: 'chernarus';
    }
}
