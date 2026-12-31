<?php

namespace App\Tests\ServerList;

use App\Seo\SeoIndex;
use App\ServerList\ServerCategories;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class SeoIndexMemoryTest extends TestCase
{
    public function testColdReadOfLargeIndexWithinFpmLimit(): void
    {
        $directory = sys_get_temp_dir().'/dayz-index-'.bin2hex(random_bytes(8));
        try {
            $servers = [];
            for ($i = 0; $i < 12500; ++$i) {
                $servers[] = ['ip' => '192.0.2.1', 'queryPort' => 10000 + $i, 'gamePort' => 2302,
                    'players' => 12, 'maxPlayers' => 60, 'name' => "Test PvE $i", 'map' => 'namalsk',
                    'mapName' => 'Namalsk', 'modIds' => ['1559212036'], 'mods' => ['CF']];
            }
            (new SeoIndex($directory, new ServerCategories()))->write($servers, [], time());
            unset($servers);
            $code = <<<'CODE'
                require $argv[1];
                $index = new App\Seo\SeoIndex($argv[2], new App\ServerList\ServerCategories());
                echo count($index->read()['servers']), ' ', $index->server('192.0.2.1-22499')['name'];
                CODE;
            $process = new Process([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'memory_limit=128M',
                '-r', $code, dirname(__DIR__, 2).'/vendor/autoload.php', $directory]);
            $process->mustRun();
            self::assertSame('12500 Test PvE 12499', $process->getOutput());
        } finally {
            (new Filesystem())->remove($directory);
        }
    }
}
