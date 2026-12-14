<?php

namespace Tests\Unit;

use App\Support\ItemTextMatcher;
use PHPUnit\Framework\TestCase;

class ItemTextMatcherTest extends TestCase
{
    public function test_tokens_drop_units_and_filler_but_keep_part_numbers(): void
    {
        $tokens = ItemTextMatcher::tokens('Supply of 10 pcs Air intake filter CLASS G4', '592x592x48 mm');

        $this->assertContains('g4', $tokens);
        $this->assertContains('592x592x48', $tokens);
        $this->assertContains('filter', $tokens);
        $this->assertNotContains('pcs', $tokens);
        $this->assertNotContains('supply', $tokens);
        $this->assertNotContains('10', $tokens);
    }

    public function test_part_number_match_is_strong_and_plurals_match(): void
    {
        $line = ItemTextMatcher::tokens('Air intake filter CLASS G4');

        $partOnly = ItemTextMatcher::similarity($line, ItemTextMatcher::tokens('G4 panel'));
        $this->assertGreaterThanOrEqual(0.75, $partOnly['score']);
        $this->assertContains('g4', $partOnly['matched']);

        $plural = ItemTextMatcher::similarity(ItemTextMatcher::tokens('intake filters'), ItemTextMatcher::tokens('intake filter'));
        $this->assertSame(1.0, $plural['score']);

        $unrelated = ItemTextMatcher::similarity($line, ItemTextMatcher::tokens('Office chair ergonomic'));
        $this->assertSame(0.0, $unrelated['score']);
    }
}
