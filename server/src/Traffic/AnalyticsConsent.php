<?php

namespace App\Traffic;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Согласие на аналитику и связь сайт → лаунчер. Без явного «да» идентификаторы не ставятся. */
final class AnalyticsConsent
{
    public const COOKIE = 'pa_consent';
    public const YES = 'yes';
    public const NO = 'no';

    public function decided(Request $request): bool
    {
        return in_array($request->cookies->get(self::COOKIE), [self::YES, self::NO], true);
    }

    public function allowed(Request $request): bool
    {
        return $request->cookies->get(self::COOKIE) === self::YES;
    }

    public function remember(Request $request, Response $response, bool $allowed): void
    {
        $response->headers->setCookie(
            Cookie::create(self::COOKIE, $allowed ? self::YES : self::NO, time() + 180 * 86400, '/', null, $request->isSecure(), false, false, Cookie::SAMESITE_LAX),
        );
    }
}
