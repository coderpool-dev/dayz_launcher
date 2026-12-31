<?php

namespace App\Seo;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Адреса страниц, открытых для индексации: для sitemap.xml и отправки в IndexNow. */
final class SeoUrls
{
    public const HOST = 'https://prepiskadayz.ru';

    public function __construct(
        private readonly SeoIndex $index,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /** @return list<array{loc: string, lastmod: int|null, fingerprint: string}> */
    public function all(): array
    {
        $updatedAt = $this->index->read()['updatedAt'] ?: null;
        $list = [
            $this->staticUrl('landing', 'templates/landing/index.html.twig'),
            ['loc' => self::HOST . $this->urls->generate('monitoring'), 'lastmod' => $updatedAt, 'fingerprint' => 'monitoring:' . (string) $updatedAt],
            $this->staticUrl('guide_mods', 'templates/landing/guide_mods.html.twig', strtotime('2026-12-31 UTC') ?: null),
            $this->staticUrl('guide_qe', 'templates/landing/guide_qe.html.twig'),
            $this->staticUrl('guide_dzsa', 'templates/landing/guide_dzsa.html.twig'),
            $this->staticUrl('guide_red_launcher', 'templates/landing/guide_red_launcher.html.twig'),
            $this->staticUrl('guide_dzsa_launcher', 'templates/landing/guide_dzsa_launcher.html.twig'),
        ];
        foreach (array_keys(MonitoringPages::modes()) as $mode) {
            $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring_mode', ['mode' => $mode]), 'lastmod' => $updatedAt, 'fingerprint' => 'mode:' . $mode . ':' . (string) $updatedAt];
        }
        foreach ($this->index->maps() as $map) {
            if ($map['servers'] >= MonitoringPages::MAP_MIN_SERVERS) {
                $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring_map', ['map' => $map['slug']]), 'lastmod' => $updatedAt, 'fingerprint' => 'map:' . $map['slug'] . ':' . (string) $updatedAt];
            }
        }
        foreach ($this->index->read()['servers'] as $server) {
            if (SeoIndex::isIndexable($server)) {
                $list[] = [
                    'loc' => self::HOST . $this->urls->generate('monitoring_server', ['slug' => $server['slug']]),
                    'lastmod' => $updatedAt,
                    'fingerprint' => $this->serverFingerprint($server),
                ];
            }
        }
        $listed = count($this->index->servers(static fn () => true));
        $pages = max(1, (int) ceil($listed / MonitoringPages::PAGE_SIZE));
        for ($page = 2; $page <= $pages; $page++) {
            $list[] = ['loc' => self::HOST . $this->urls->generate('monitoring', ['page' => $page]), 'lastmod' => $updatedAt, 'fingerprint' => 'page:' . $page . ':' . (string) $updatedAt];
        }
        $list[] = $this->staticUrl('download_latest', 'templates/landing/download.html.twig');

        return $list;
    }

    /**
     * Языковые адреса той же страницы: русский, английский и вариант без выбора языка.
     *
     * @return array{ru: string, en: string, x-default: string}
     */
    public static function languageAlternates(string $loc): array
    {
        $separator = str_contains($loc, '?') ? '&' : '?';

        return [
            'ru' => $loc,
            'en' => $loc . $separator . 'lang=en',
            'x-default' => $loc,
        ];
    }

    /** @return array{loc: string, lastmod: int|null, fingerprint: string} */
    private function staticUrl(string $route, string $template, ?int $fallback = null): array
    {
        $path = $this->projectDir . '/' . $template;
        $mtime = is_file($path) ? filemtime($path) : false;
        $lastmod = $mtime !== false ? $mtime : $fallback;
        $loc = self::HOST . $this->urls->generate($route);

        return ['loc' => $loc, 'lastmod' => $lastmod, 'fingerprint' => $route . ':' . (string) $lastmod];
    }

    /** @param array<string, mixed> $server */
    private function serverFingerprint(array $server): string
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
            $server['offline'] ?? false,
            $server['perspective'] ?? '',
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
