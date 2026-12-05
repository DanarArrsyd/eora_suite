<?php

declare(strict_types=1);

namespace App\Modules\Traceability\Variance;

/**
 * The formulas of doc 02 "Theoretical pcs conversion" and ADR-0005 (GYV, PvS, UMV), pure and in decimal strings
 * (bcmath), so golden values are reproduced exactly. Units are fixed by the conversion profile inputs (FormulaCatalog):
 * mm, g/cm3, kg; a whole theoretical piece is floored (ADR-0005 rounding table), percentages come from unrounded operands.
 */
final class VarianceFormulas
{
    private const int SCALE = 10;

    /**
     * COIL_V1: usable length L (mm) = Ckg × 10^6 / (density × thickness × width); whole strokes = floor((L − head/tail −
     * setup) / pitch), never negative; T = strokes × parts per stroke. Returns [t_raw, t].
     *
     * @param  numeric-string  $ckg
     * @param  array<string, numeric-string>  $cp  thickness_mm, width_mm, density_g_cm3, pitch_mm, parts_per_stroke, head_tail_mm, setup_mm
     * @return array{0: numeric-string, 1: numeric-string}
     */
    public static function coilT(string $ckg, array $cp): array
    {
        $length = bcdiv(bcmul($ckg, '1000000', self::SCALE), bcmul(bcmul($cp['density_g_cm3'], $cp['thickness_mm'], self::SCALE), $cp['width_mm'], self::SCALE), self::SCALE);
        $usable = bcsub(bcsub($length, $cp['head_tail_mm'] ?? '0', self::SCALE), $cp['setup_mm'] ?? '0', self::SCALE);
        $raw = bcmul(bcdiv(self::atLeastZero($usable), $cp['pitch_mm'], self::SCALE), $cp['parts_per_stroke'], self::SCALE);
        $strokes = self::floor(bcdiv(self::atLeastZero($usable), $cp['pitch_mm'], self::SCALE));

        return [self::round6($raw), bcmul($strokes, self::floor($cp['parts_per_stroke']), 0)];
    }

    /**
     * SHEET_V1: T = (sheets consumed − setup sheets, never negative) × usable blanks per sheet × parts per blank.
     *
     * @param  numeric-string  $sheets
     * @param  array<string, numeric-string>  $cp  blanks_per_sheet, parts_per_blank, setup_sheets
     * @return array{0: numeric-string, 1: numeric-string}
     */
    public static function sheetT(string $sheets, array $cp): array
    {
        $eligible = self::atLeastZero(bcsub($sheets, $cp['setup_sheets'] ?? '0', self::SCALE));
        $raw = bcmul(bcmul($eligible, $cp['blanks_per_sheet'], self::SCALE), $cp['parts_per_blank'], self::SCALE);

        return [self::round6($raw), self::floor($raw)];
    }

    /**
     * Weight of one sheet in kg: thickness × width × length (mm) × density (g/cm3) / 10^6.
     *
     * @param  array<string, numeric-string>  $cp
     * @return numeric-string
     */
    public static function sheetKg(array $cp): string
    {
        return bcdiv(bcmul(bcmul(bcmul($cp['thickness_mm'], $cp['width_mm'], self::SCALE), $cp['length_mm'], self::SCALE), $cp['density_g_cm3'], self::SCALE), '1000000', self::SCALE);
    }

    /**
     * I-1 GYV = T − (G + NR + NJ + O); [gyv, pct of T or null when T is 0].
     *
     * @param  numeric-string  $t
     * @param  numeric-string  $accounted
     * @return array{0: numeric-string, 1: ?numeric-string}
     */
    public static function gyv(string $t, string $accounted): array
    {
        $gyv = bcsub($t, $accounted, 0);

        return [$gyv, self::pct(bcsub($t, $accounted, self::SCALE), $t)];
    }

    /**
     * I-2 E = floor(T × SY), PvS = G − E; [e_raw, e, pvs, pct of E].
     *
     * @param  numeric-string  $t
     * @param  numeric-string  $sy
     * @param  numeric-string  $good
     * @return array{0: numeric-string, 1: numeric-string, 2: numeric-string, 3: ?numeric-string}
     */
    public static function pvs(string $t, string $sy, string $good): array
    {
        $raw = bcmul($t, $sy, self::SCALE);
        $e = self::floor($raw);

        return [self::round6($raw), $e, bcsub($good, $e, 0), self::pct(bcsub($good, $e, self::SCALE), $e)];
    }

    /**
     * I-3 UMV = Ckg − (Σ pieces × NW + S + D); [umv, pct of Ckg].
     *
     * @param  numeric-string  $ckg
     * @param  numeric-string  $piecesKg
     * @param  numeric-string  $scrapKg
     * @param  numeric-string  $otherKg
     * @return array{0: numeric-string, 1: ?numeric-string}
     */
    public static function umv(string $ckg, string $piecesKg, string $scrapKg, string $otherKg = '0'): array
    {
        $umv = bcsub($ckg, bcadd(bcadd($piecesKg, $scrapKg, self::SCALE), $otherKg, self::SCALE), self::SCALE);

        return [self::round6($umv), self::pct($umv, $ckg)];
    }

    /**
     * Over-report guard (BR-OUT-07): reported pieces above T × (1 + guard %); the tenant guard defaults to 0 %.
     *
     * @param  numeric-string  $t
     * @param  numeric-string  $reported
     * @param  numeric-string  $guardPct
     */
    public static function overReported(string $t, string $reported, string $guardPct = '0'): bool
    {
        return bccomp($reported, bcmul($t, bcadd('1', bcdiv($guardPct, '100', self::SCALE), self::SCALE), self::SCALE), self::SCALE) > 0;
    }

    /**
     * Percent with 2 decimals, half-even (ADR-0005), from unrounded operands; null when the base is zero.
     *
     * @param  numeric-string  $value
     * @param  numeric-string  $base
     * @return ?numeric-string
     */
    public static function pct(string $value, string $base): ?string
    {
        if (bccomp($base, '0', self::SCALE) === 0) {
            return null;
        }
        $p = bcdiv(bcmul($value, '100', self::SCALE), $base, self::SCALE);

        return self::halfEven($p, 2);
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function floor(string $value): string
    {
        $int = bcadd($value, '0', 0);

        return bccomp($value, $int, self::SCALE) < 0 ? bcsub($int, '1', 0) : $int;
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function atLeastZero(string $value): string
    {
        return bccomp($value, '0', self::SCALE) < 0 ? '0' : $value;
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function round6(string $value): string
    {
        return self::halfEven($value, 6);
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function halfEven(string $value, int $places): string
    {
        $factor = bcpow('10', (string) $places, 0);
        $scaled = bcmul($value, $factor, self::SCALE);
        $negative = bccomp($scaled, '0', self::SCALE) < 0;
        $abs = $negative ? bcmul($scaled, '-1', self::SCALE) : $scaled;
        $int = bcadd($abs, '0', 0);
        $fraction = bcsub($abs, $int, self::SCALE);
        $cmp = bccomp($fraction, '0.5', self::SCALE);
        if ($cmp > 0 || ($cmp === 0 && ((int) substr($int, -1)) % 2 === 1)) {
            $int = bcadd($int, '1', 0);
        }
        $rounded = bcdiv($int, $factor, $places);

        return $negative ? bcmul($rounded, '-1', $places) : $rounded;
    }
}
