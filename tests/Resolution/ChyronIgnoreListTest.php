<?php

namespace RichmondSunlight\VideoProcessor\Tests\Resolution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Resolution\ChyronIgnoreList;
use RichmondSunlight\VideoProcessor\Resolution\NonNameText;

/**
 * config/chyron_ignore.yaml, checked against text read from production video:
 * what recurs where a name plate or bill number belongs, but is neither.
 */
class ChyronIgnoreListTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function notNames(): array
    {
        return [
            'banner' => ['SENATE OF VIRGINIA'],
            'banner with a stray letter' => ['SENATE OF VIRGINIA A'],
            'banner with its space lost and a misreading' => ['SENATEOF VIRGINA'],
            'old House banner, misread' => ['THE WRGJNIA HOUSE OF DELEGATE:'],
            'room' => ['GENERAL ASSEMBLY BUILDING S A'],
            'room, joined' => ['FINANCE APPROPRIATIONS ROOM O'],
            'status card' => ['THE SENATE IS AT EASE'],
            'status card 2' => ['SENATE IS IN RECESS UNTIL P.M.'],
            'caption' => ['VIA VIDEO CONFERENCE'],
            'caption, joined' => ['VIAVIDEO CONFERENCE'],
            'caption 2' => ['PUBLIC TESTIMONY'],
            'Lieutenant Governor' => ['WINSOME EARLE-SEARS. LIEUTENANT GOVERNOR'],
            'a former senator as Lieutenant Governor' => ['GHAZALA F. HASHMI LIEUTENANT GOVERNOR A'],
            'clerk' => ['SUSAN CLARKE SCHAAR CLERK OF THESENATE ES'],
            'clerk without a title' => ['G. PAUL NARDO'],
            'deputy clerk' => ['TARA H. PERKINSON. CHIEF DEPUTY CLERK'],
            'committee' => ['COURTS OF JUSTICE A'],
            'committee, joined' => ['PRIVILEGES ANDELECTIONS'],
            'committee, joined 2' => ['GENERALLAWS AND TECHNOLOGY'],
            'subcommittee' => ['SFAC RESOURCES'],
            'one-word committee' => ['TRANSPORTATION -'],
            'noise' => ['EEE'],
            'noise 2' => ['SE EE EE'],
            'noise linked 101 times' => ['A EE'],
            'noise 3' => ['OOOO'],
            'noise with a stray letter' => ['EEE EES YE'],
            'a title and no name' => ['Senator No'],
        ];
    }

    #[DataProvider('notNames')]
    public function testIsNotAName(string $text): void
    {
        $this->assertTrue(NonNameText::matches($text), $text);
    }

    /** @return array<string,array{string}> */
    public static function names(): array
    {
        return [
            'senator' => ['SCOTT A. SUROVELL A'],
            'a former senator, before she was Lieutenant Governor' => ['GHAZALA F. HASHMI'],
            'run together' => ['DANICAA.ROEM'],
            'nickname' => ['J.D. DANNY DIGGS'],
            'old House plate' => ['DEL. M. KIRKLAND COX'],
            'title and a short surname' => ['DELEGATE COX'],
            'House speaker list' => ['Delegate Watts'],
            'old Senate plate' => ['SENATOR SASLAW'],
            'a phrase inside a name is not the phrase' => ['KATE A SEARS'],
            'a delegate named like a word on the list' => ['DEL. ROBERT D. ORROCK. SR.'],
            'an l read as a bar' => ['Senator Sas|aw'],
            'an l read as a bar 2' => ["Senator Co|ga'n\""],
        ];
    }

    #[DataProvider('names')]
    public function testIsAName(string $text): void
    {
        $this->assertFalse(NonNameText::matches($text), $text);
    }

    /** @return array<string,array{string}> */
    public static function notBills(): array
    {
        return [
            'heading, misread' => ['ATE BULLS 0'],
            'heading, misread 2' => ['I18 DIIIS O'],
            'heading 3' => ['HBS W/ SENATE AMENDMENTS .5'],
            'heading 4' => ['535 3RD READING REGULAR .5'],
            'heading 5' => ['SENATE BILLS ON THIRD READING'],
        ];
    }

    #[DataProvider('notBills')]
    public function testIsNotABill(string $text): void
    {
        $this->assertTrue(ChyronIgnoreList::default()->ignoresBill($text), $text);
    }

    /** @return array<string,array{string}> */
    public static function bills(): array
    {
        return [
            'bill' => ['HB 1500'],
            'Senate floor form' => ['S.B. 956'],
            'a bill under a heading is the bill' => ['HB 1500 CONFERENCE REPORT'],
            'resolution' => ['HJ 42'],
        ];
    }

    #[DataProvider('bills')]
    public function testIsABill(string $text): void
    {
        $this->assertFalse(ChyronIgnoreList::default()->ignoresBill($text), $text);
    }

    public function testReadsItsOwnList(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ignore') . '.yaml';
        file_put_contents($path, "speakers:\n  - HALL OF STATES\nbills:\n  - DOCKET\n");
        try {
            $list = ChyronIgnoreList::fromFile($path);
            $this->assertTrue($list->ignoresSpeaker('THE HALL OF STATES'));
            $this->assertTrue($list->ignoresSpeaker('HALLOF STATES'));
            $this->assertFalse($list->ignoresSpeaker('SENATE OF VIRGINIA'));
            $this->assertTrue($list->ignoresBill('DOCKET 4'));
        } finally {
            @unlink($path);
        }
    }
}
