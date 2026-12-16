<?php

namespace Tests\Unit;

use App\Support\V1\ListingRow;
use PHPUnit\Framework\TestCase;

/**
 * Reading a listing's boundary out of the column it is stored in.
 *
 * Two shapes are in the data: a JSON array of {key, value} rings, and — in
 * 49 of the 109 listings that have an `area` — the pipe-joined coordinate
 * string on its own. The second was returning nothing, so a property with a
 * boundary drawn on it showed none on the map.
 */
class ListingGeometryTest extends TestCase
{
    public function test_a_json_wrapped_ring_is_read(): void
    {
        $raw = '[{"key":"5tdaylk5p","value":"49.3943,-114.2542|49.3930,-114.2519|"}]';

        $rings = ListingRow::geometry($raw);

        $this->assertCount(1, $rings);
        $this->assertSame('5tdaylk5p', $rings[0]['key']);
        $this->assertStringContainsString('49.3943,-114.2542', $rings[0]['value']);
    }

    public function test_a_bare_pipe_joined_ring_is_read(): void
    {
        $raw = '49.3925,-114.0682|49.3996,-114.0683|49.4001,-114.0682|';

        $rings = ListingRow::geometry($raw);

        $this->assertCount(1, $rings, 'A bare ring was dropped; the boundary would not draw.');
        $this->assertNull($rings[0]['key']);
        $this->assertSame($raw, $rings[0]['value']);
    }

    public function test_entries_without_a_value_are_dropped(): void
    {
        $raw = '[{"key":"a"},{"key":"b","value":"49.1,-114.1|49.2,-114.2|"}]';

        $this->assertCount(1, ListingRow::geometry($raw));
    }

    /**
     * The old site's map splits a bare value on '=' before building its
     * polygon paths, so a listing with two rings stored that way must come
     * back as two rings, not one joined shape.
     */
    public function test_a_bare_value_with_several_rings_is_split(): void
    {
        $raw = '51.85,-113.80|51.85,-113.79|51.83,-113.79|=51.90,-113.70|51.91,-113.71|51.92,-113.72|';

        $rings = ListingRow::geometry($raw);

        $this->assertCount(2, $rings);
        $this->assertStringContainsString('51.85,-113.80', $rings[0]['value']);
        $this->assertStringContainsString('51.90,-113.70', $rings[1]['value']);
        $this->assertStringNotContainsString('=', $rings[1]['value']);
    }

    /**
     * Nothing that is not coordinates becomes a ring. A pipe alone is not
     * enough — a ring has comma-separated pairs in it.
     */
    public function test_junk_yields_no_rings(): void
    {
        foreach ([null, '', '[]', 'null', 'not geometry', 'a|b|c', '{}'] as $raw) {
            $this->assertSame([], ListingRow::geometry($raw), 'Read a ring out of '.var_export($raw, true));
        }
    }
}
