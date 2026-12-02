<?php

namespace Tests\Unit;

use App\Enums\AssetSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tahap 2 — the AssetSource enum: stable stored values, UI labels, and the
 * lenient-but-never-guessing input normalisation used by forms and the importer.
 */
class AssetSourceTest extends TestCase
{
    public function test_the_seven_stored_values_are_stable_and_in_db_enum_order(): void
    {
        $this->assertSame(
            ['bosda', 'bosp', 'bostk', 'yayasan', 'lainnya', 'belum_diberi_keterangan', 'pt_badak_ngl'],
            AssetSource::values(),
        );
        $this->assertCount(7, AssetSource::cases());
        $this->assertSame(AssetSource::BelumDiberiKeterangan, AssetSource::DEFAULT);
    }

    public function test_the_original_six_values_are_unchanged_and_pt_badak_ngl_is_appended_last(): void
    {
        $this->assertSame(
            ['bosda', 'bosp', 'bostk', 'yayasan', 'lainnya', 'belum_diberi_keterangan'],
            array_slice(AssetSource::values(), 0, 6),
        );
        $this->assertSame(AssetSource::PtBadakNgl, AssetSource::cases()[6]);
        $this->assertSame('pt_badak_ngl', AssetSource::PtBadakNgl->value);
    }

    public function test_labels(): void
    {
        $this->assertSame(
            ['BOSDA', 'BOSP', 'BOSTK', 'Yayasan', 'Lainnya', 'Belum diberi keterangan', 'PT Badak NGL'],
            array_map(fn (AssetSource $s) => $s->label(), AssetSource::cases()),
        );
    }

    /** @return array<string, array{string, string}> */
    public static function recognisedInputProvider(): array
    {
        return [
            'value' => ['bosda', 'bosda'],
            'upper label' => ['BOSDA', 'bosda'],
            'padded' => ['  bosp  ', 'bosp'],
            'mixed case label' => ['YaYaSaN', 'yayasan'],
            'label with spaces' => ['Belum diberi keterangan', 'belum_diberi_keterangan'],
            'collapsed whitespace' => ["Belum \t diberi   KETERANGAN", 'belum_diberi_keterangan'],
            'slug' => ['belum_diberi_keterangan', 'belum_diberi_keterangan'],
            'lainnya' => ['LAINNYA', 'lainnya'],
            'pt badak ngl label' => ['PT Badak NGL', 'pt_badak_ngl'],
            'pt badak ngl slug' => ['pt_badak_ngl', 'pt_badak_ngl'],
            'pt badak ngl upper padded' => ['  PT   BADAK NGL ', 'pt_badak_ngl'],
        ];
    }

    #[DataProvider('recognisedInputProvider')]
    public function test_from_input_normalises_recognised_values(string $input, string $expected): void
    {
        $this->assertSame($expected, AssetSource::fromInput($input)?->value);
    }

    public function test_from_input_never_guesses_and_never_maps_to_yayasan(): void
    {
        foreach ([null, '', '   ', 'YYS', 'Yayasan Lama', 'bos', 'dana desa', 'belum', 'PT. Badak NGL', 'Badak', 'Badak NGL'] as $input) {
            $this->assertNull(AssetSource::fromInput($input), var_export($input, true));
        }
    }

    public function test_canonical_or_original_leaves_unrecognised_input_for_validation_to_reject(): void
    {
        $this->assertSame('bostk', AssetSource::canonicalOrOriginal(' BOSTK '));
        $this->assertSame('xyz', AssetSource::canonicalOrOriginal('xyz'));
        $this->assertNull(AssetSource::canonicalOrOriginal(null));
        $this->assertSame(['bosda'], AssetSource::canonicalOrOriginal(['bosda']));
    }
}
