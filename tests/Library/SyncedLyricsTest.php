<?php

namespace App\Tests\Library;

use App\Library\SyncedLyrics;
use PHPUnit\Framework\TestCase;

final class SyncedLyricsTest extends TestCase
{
    public function testLinesComeWithWhenTheyStartInSeconds(): void
    {
        self::assertSame(
            [['time' => 36.73, 'text' => 'First line'], ['time' => 72.5, 'text' => 'Second line'], ['time' => 605.0, 'text' => 'Late line']],
            SyncedLyrics::lines("[00:36.73] First line\n[01:12.5]Second line\n[10:05] Late line"),
        );
    }

    public function testALineWithSeveralTimestampsIsSungEachTimeInOrder(): void
    {
        self::assertSame(
            [['time' => 10.0, 'text' => 'Chorus'], ['time' => 20.0, 'text' => 'Verse'], ['time' => 30.0, 'text' => 'Chorus']],
            SyncedLyrics::lines("[00:10.00][00:30.00] Chorus\n[00:20.00] Verse"),
        );
    }

    public function testTagsAndUntimedLinesAreLeftOutAndEmptyLinesKeptAsPauses(): void
    {
        self::assertSame(
            [['time' => 1.0, 'text' => 'Sung'], ['time' => 5.0, 'text' => ''], ['time' => 9.0, 'text' => 'Again']],
            SyncedLyrics::lines("[ar:Someone]\n[ti:Song]\nA line without time\n[00:01.00] Sung\n[00:05.00]\n[00:09.00] Again"),
        );
    }

    public function testAPositiveOffsetShowsTheLinesSooner(): void
    {
        self::assertSame(
            [['time' => 0.0, 'text' => 'Starts at once'], ['time' => 9.5, 'text' => 'Then']],
            SyncedLyrics::lines("[offset:+500]\n[00:00.20] Starts at once\n[00:10.00] Then"),
        );
    }

    public function testTheWordsAloneKeepALineEach(): void
    {
        self::assertSame("First line\nSecond line", SyncedLyrics::plain("[ar:Someone]\n[00:01.00] First line\n[00:02.00] Second line\n"));
    }

    public function testATextIsLrcWhenMostOfItsLinesAreTimed(): void
    {
        self::assertTrue(SyncedLyrics::isSynced("[00:01.00] One\n[00:02.00] Two\nUntimed"));
        self::assertFalse(SyncedLyrics::isSynced("One\nTwo\n[00:02.00] Three"));
        self::assertFalse(SyncedLyrics::isSynced("[Chorus]\nSing it"));
        self::assertFalse(SyncedLyrics::isSynced(''));
    }
}
