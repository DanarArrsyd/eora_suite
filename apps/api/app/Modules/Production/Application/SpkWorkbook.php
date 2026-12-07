<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Platform\Import\XlsxFile;
use DateTimeImmutable;
use DateTimeZone;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * One SPK as an Excel sheet shaped like the factory's SPK LINE form (doc 38 §2, slice 4): header, one row per line with
 * hours and plan vs actual, the load per machine and shift against capacity, and signature boxes (prepared, received,
 * acknowledged). Text is escaped so nothing starts a formula; numbers are typed. No logo or watermark until O-010.
 */
final class SpkWorkbook
{
    /** Column widths of the line table; actual time and remark are filled in by hand on the printout. */
    private const array WIDTHS = [8, 14, 28, 18, 8, 16, 10, 22, 8, 8, 10, 7, 9, 9, 8, 10, 10, 8, 11, 28, 12, 20];

    private const array STATUS = ['DRAFT' => 'Draft', 'RELEASED' => 'Released', 'CLOSED' => 'Closed', 'CANCELLED' => 'Cancelled', 'SUPERSEDED' => 'Superseded'];

    /**
     * A typed number when a float holds the decimal exactly (what a spreadsheet stores), else the exact decimal as text:
     * quantities are numeric(18,6), more digits than a float keeps (Codex on #116).
     */
    private static function number(mixed $value): float|string|null
    {
        if (! is_numeric($value)) {
            return null;
        }
        $exact = SpkHours::plain(bcadd((string) $value, '0', 6));
        $float = (float) $exact;

        return SpkHours::plain(bcadd(sprintf('%.6F', $float), '0', 6)) === $exact && strlen(str_replace(['-', '.'], '', $exact)) <= 15 ? $float : $exact;
    }

    /** @param  array<string, mixed>  $spk  the SPK as the screen reads it (SpkController::detail) */
    public static function write(string $path, array $spk, string $company, string $exportedBy, DateTimeZone $zone): void
    {
        $bold = (new Style)->withFontBold(true);
        $title = (new Style)->withFontBold(true)->withFontSize(14);
        $writer = new Writer;
        $writer->openToFile($path);
        $sheet = $writer->getCurrentSheet();
        $sheet->setName('SPK');
        foreach (self::WIDTHS as $i => $width) {
            $sheet->setColumnWidth((float) $width, $i + 1);
        }
        $text = static fn (mixed $v): ?string => $v === null || $v === '' ? null : XlsxFile::safe(is_scalar($v) ? (string) $v : '');
        $num = static fn (mixed $v): float|string|null => self::number($v);
        $local = static fn (?string $instant): ?string => $instant === null ? null : (new DateTimeImmutable($instant))->setTimezone($zone)->format('Y-m-d H:i');

        $code = $spk['code'] === null ? 'Draft' : $spk['code'].((int) $spk['revision'] > 1 ? ' rev '.$spk['revision'] : '');
        $writer->addRow(Row::fromValuesWithStyle(['SPK — production order per line'], $title));
        $writer->addRow(Row::fromValues([$text($company)]));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(['Production date', $text($spk['productionDate']), null, 'Line', $text($spk['workCenterCode'].' · '.$spk['workCenterName'])]));
        $writer->addRow(Row::fromValues(['SPK number', $text($code), null, 'Status', self::STATUS[$spk['status']] ?? $text($spk['status'])]));
        $writer->addRow(Row::fromValues(['Released', $text(trim(($local($spk['releasedAt'] ?? null) ?? '').' '.($spk['releasedByName'] ?? ''))), null,
            'Reference', $text($spk['reference'] ?? null)]));
        if (($spk['hoursPerShift'] ?? null) !== null) {
            $writer->addRow(Row::fromValues(['Hours per shift', $num($spk['hoursPerShift'])]));
        }
        $writer->addRow(Row::fromValues([]));

        $writer->addRow(Row::fromValuesWithStyle(['Priority', 'Part', 'Part name', 'Work order', 'Op', 'Process', 'Machine', 'Machine name', 'Shift', 'SPH',
            'Planned', 'Unit', 'Setup (min)', 'QC sample (min)', 'Hours', 'Made (good + NG)', 'Good', 'NG', 'Remaining', 'Note', 'Actual time (h)', 'Remark'], $bold));
        foreach ($spk['lines'] as $l) {
            $p = $l['progress'];
            $writer->addRow(Row::fromValues([
                (int) $l['priority'], $text($l['itemCode']), $text($l['itemName']), $text($l['workOrderCode']), $text($l['opSeq'].'/'.$l['opCount']),
                $text($l['processName']), $text($l['machineCode']), $text($l['machineName']), $text($l['shiftCode']),
                $num($l['sph']), $num($l['plannedQty']), $text($l['uomCode']), $num($l['setupMinutes']), $num($l['qcSampleMinutes']), $num($l['hours']),
                $num($p['doneQty']), $num($p['goodQty']), $num(bcadd(SpkHours::num($p['ngReworkQty']), SpkHours::num($p['ngRejectQty']), 6)), $num($p['remainingQty']),
                $text(trim(($l['note'] ?? '').($l['carriedFromSpk'] ? ' (carried over from '.$l['carriedFromSpk'].')' : ''))), null, null,
            ]));
        }
        $writer->addRow(Row::fromValues([]));

        $writer->addRow(Row::fromValuesWithStyle(['Machine load'], $bold));
        $writer->addRow(Row::fromValuesWithStyle(['Machine', 'Machine name', 'Shift', 'Planned (h)', 'Capacity (h)', 'Balance (h)', 'Overloaded'], $bold));
        foreach ($spk['machineLoad'] as $m) {
            foreach ($m['shifts'] as $s) {
                $writer->addRow(Row::fromValues([$text($m['machineCode']), $text($m['machineName']), $text($s['shiftCode'] ?? 'No shift'),
                    $num($s['hours']), $num($s['capacityHours']), $num($s['balanceHours']), $s['overloaded'] ? 'Yes' : 'No']));
            }
            if ((int) $m['notCalculableLines'] > 0) {
                $writer->addRow(Row::fromValues([$text($m['machineCode']), null, null, null, null, null, $m['notCalculableLines'].' line(s) without SPH: not calculable']));
            }
        }
        $writer->addRow(Row::fromValues([]));

        $writer->addRow(Row::fromValuesWithStyle(['Prepared by (PPIC)', null, null, 'Received by (Production)', null, null, 'Acknowledged by (HR)'], $bold));
        for ($i = 0; $i < 3; $i++) {
            $writer->addRow(Row::fromValues([]));
        }
        $writer->addRow(Row::fromValues(['Name / date', null, null, 'Name / date', null, null, 'Name / date']));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues([$text(sprintf('Exported from EORA by %s on %s (%s). Made and remaining are read from production postings at that time; the SPK itself posts no stock.',
            $exportedBy === '' ? 'a user' : $exportedBy, (new DateTimeImmutable('now', $zone))->format('Y-m-d H:i'), $zone->getName()))]));
        $writer->close();
    }
}
