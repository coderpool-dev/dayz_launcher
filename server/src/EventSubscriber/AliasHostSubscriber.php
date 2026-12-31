<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Публичные HTML-страницы старого хоста ведут на официальный prepiskadayz.ru.
 * API, установщик и обновления остаются на dayz.sonetcord.ru для установленных лаунчеров.
 */
final class AliasHostSubscriber implements EventSubscriberInterface
{
    private const ALIAS_HOSTS = ['dayz.sonetcord.ru'];
    private const OFFICIAL_HOST = 'https://prepiskadayz.ru';
    private const PUBLIC_PREFIXES = [
        '/dayz-qe',
        '/dzsa-launcher',
        '/krasnyy-launcher-dayz',
        '/dzsa-launcher-ne-rabotaet',
        '/support',
        '/monitoring',
        '/llms.txt',
        '/robots.txt',
        '/sitemap.xml',
    ];

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 40]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!in_array($request->getHost(), self::ALIAS_HOSTS, true)) {
            return;
        }
        if (!$request->isMethod('GET') && !$request->isMethod('HEAD')) {
            return;
        }

        $path = $request->getPathInfo();
        if ($path !== '/' && !$this->isPublicPath($path)) {
            return;
        }

        $target = self::OFFICIAL_HOST . $request->getRequestUri();
        $event->setResponse(new RedirectResponse($target, 301));
    }

    private function isPublicPath(string $path): bool
    {
        foreach (self::PUBLIC_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
