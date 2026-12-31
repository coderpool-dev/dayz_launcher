<?php

namespace App\Tests\ServerList;

use App\ServerList\Utf8Text;
use PHPUnit\Framework\TestCase;

final class Utf8TextTest extends TestCase
{
    public function testRemovesReplacementCharacters(): void
    {
        self::assertSame("\u{00B9}PVP1995", Utf8Text::clean("\u{FFFD}\u{00B9}\u{FFFD}PVP1995"));
        self::assertSame('Квест', Utf8Text::clean("Квест\u{FFFD}"));
    }
}
