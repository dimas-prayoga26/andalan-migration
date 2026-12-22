<?php

namespace Tests\Unit\Services\Claude;

use App\Services\Claude\UnfinishedAnswer;
use PHPUnit\Framework\TestCase;

class ClaudeDraftTest extends TestCase
{
    public function test_fields_are_read_from_an_unfinished_answer(): void
    {
        $this->assertSame([
            ['name' => 'option_1', 'text' => null, 'isComplete' => false],
            ['name' => 'angle', 'text' => 'Promo "besar"', 'isComplete' => true],
            ['name' => 'caption', 'text' => "Baris satu\nBaris", 'isComplete' => false],
        ], UnfinishedAnswer::fields('{"option_1": {"angle": "Promo \"besar\"", "caption": "Baris satu\nBaris'));
    }

    public function test_every_cut_of_an_answer_can_be_read(): void
    {
        $caption = "Karpet \"baru\" \\ 20%\n🕌 \"caption\": \"bukan field\" é";
        $json = (string) json_encode(['caption' => $caption]);

        foreach (range(0, strlen($json)) as $length) {
            $this->assertTrue(str_starts_with($caption, UnfinishedAnswer::text(substr($json, 0, $length), 'caption')), "Cut after {$length} characters");
        }

        $this->assertSame($caption, UnfinishedAnswer::text($json, 'caption'));
    }

    public function test_a_long_answer_can_be_read(): void
    {
        $svg = str_repeat("<rect x='1'/>\n", 7000);

        $this->assertSame($svg, UnfinishedAnswer::text((string) json_encode(['svg' => $svg]), 'svg'));
    }
}
