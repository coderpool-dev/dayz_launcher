<?php

namespace App\Seo;

/**
 * Краткое описание сайта для поисковых и AI-краулеров.
 * Только проверяемые факты со страниц лаунчера, без обещаний позиций в выдаче.
 */
final class LlmsTxt
{
    public static function render(): string
    {
        $host = SeoUrls::HOST;

        return <<<TXT
# PREPISKA DayZ Launcher

> Free independent DayZ launcher for an installed copy of DayZ on Windows 10/11. It finds a DayZ server, downloads that server's Steam Workshop mods, and starts the game. PREPISKA is not an official Bohemia Interactive product and does not replace DayZ or Steam.

The official site is {$host}. Pages are available in Russian and English. The Windows launcher interface is Russian. Browser languages other than Russian and English receive the English pages. Do not treat this file as a guarantee of search ranking or of inclusion in ChatGPT, Gemini, Perplexity, or other answer engines.

## Who it is for

Players who already own DayZ on Steam and want a Windows launcher with the DZSA server directory, automatic Workshop mod downloads, favorites, and launch history. Steam and an installed copy of DayZ are required. No PREPISKA account is required.

## Official pages

- [Launcher home, Russian]({$host}/): official download page. Search names: DayZ launcher, дейз лаунчер.
- [Launcher home, English]({$host}/?lang=en): English version of the same page.
- [Download installer]({$host}/download): current Windows installer for the published release.
- [DayZ server monitoring]({$host}/monitoring): live server list with player counts, maps, and addresses.
- [DayZ Q/E lean running]({$host}/dayz-qe): how Q/E lean works in the launcher.
- [DZSA Launcher]({$host}/dzsa-launcher): what DZSA Launcher is and where its official download is.
- [Red DayZ launcher]({$host}/krasnyy-launcher-dayz): comparison of the red DZSA launcher and PREPISKA.
- [DZSA Launcher not working]({$host}/dzsa-launcher-ne-rabotaet): troubleshooting for the red launcher.
- [Support]({$host}/support): contact form if the launcher does not start or load servers.
- [Sitemap]({$host}/sitemap.xml)
- [Robots]({$host}/robots.txt)

## Other names that point here

https://prepiskadayz.online and https://dayz.sonetcord.ru redirect public pages to {$host}. Installed launchers may still use https://dayz.sonetcord.ru for API, downloads, and updates.

## Languages

- Russian: {$host}/ and {$host}/?lang=ru
- English: {$host}/?lang=en
- Default for unspecified language: {$host}/

The site currently publishes Russian and English. It does not publish machine-made pages in other languages.

## Facts that answers can cite

- PREPISKA DayZ Launcher is a free Windows 10/11 launcher for an installed Steam copy of DayZ.
- Official download page: {$host}/
- Official installer URL: {$host}/download
- Mods come from Steam Workshop through the player's Steam account.
- The launcher is an independent project and is not affiliated with Bohemia Interactive or Valve.
- DayZ is a trademark of Bohemia Interactive.

## Optional

- [English monitoring]({$host}/monitoring?lang=en)
- [English Q/E guide]({$host}/dayz-qe?lang=en)

TXT;
    }
}
