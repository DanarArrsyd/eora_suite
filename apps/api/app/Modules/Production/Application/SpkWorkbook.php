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
    private const array WIDTHS = [8, 14, 28, 18, 8, 16, 10, 22, 8, 8, 10, 7, 9, 9, 8, 10, 10, 8, 11, 28, 12, 20, 30];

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

    /**
     * @param  array<string, mixed>  $spk  the SPK as the screen reads it (SpkController::detail)
     * @param  array<string, array{partNo: ?string, pairedPartNo?: ?string, material: ?string, conv: ?string}>  $extras  SpkPrintData::extras
     */
    public static function write(string $path, array $spk, string $company, string $exportedBy, DateTimeZone $zone, array $extras = []): void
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
            'Planned', 'Unit', 'Setup (min)', 'QC sample (min)', 'Hours', 'Made (good + NG)', 'Good', 'NG', 'Remaining', 'Note', 'Actual time (h)', 'Remark', 'Material'], $bold));
        foreach ($spk['lines'] as $l) {
            $p = $l['progress'];
            $good = SpkHours::num($p['goodQty']);
            $ng = bcadd(SpkHours::num($p['ngReworkQty']), SpkHours::num($p['ngRejectQty']), 6);
            $writer->addRow(Row::fromValues([
                (int) $l['priority'], $text($l['itemCode']), $text($l['itemName']), $text($l['workOrderCode']), $text($l['opSeq'].'/'.$l['opCount']),
                $text($l['processName']), $text($l['machineCode']), $text($l['machineName']), $text($l['shiftCode']),
                $num($l['sph']), $num($l['plannedQty']), $text($l['uomCode']), $num($l['setupMinutes']), $num($l['qcSampleMinutes']), $num($l['hours']),
                $num(bcadd($good, $ng, 6)), $num($good), $num($ng), $num($p['remainingQty']),
                $text(trim(($l['note'] ?? '').($l['carriedFromSpk'] ? ' (carried over from '.$l['carriedFromSpk'].')' : '')
                    // one stroke makes both, so this row's remaining may be 0 while its own part is short
                    .(($l['pairedItemCode'] ?? null) === null ? '' : ' Remaining is of both parts: it follows the part with more pieces.'))), null, null,
                $text($extras[(string) ($l['id'] ?? '')]['material'] ?? null),
            ]));
            if (($l['pairedItemCode'] ?? null) !== null) {
                // the second part of the same strokes (D-164 R-8), as on the PDF: its own quantity and results; machine, hours and
                // what is left of the line stand in the row above
                $good = SpkHours::num($p['pairedGoodQty']);
                $ng = bcadd(SpkHours::num($p['pairedNgReworkQty']), SpkHours::num($p['pairedNgRejectQty']), 6);
                $writer->addRow(Row::fromValues([null, $text($l['pairedItemCode']), $text($l['pairedItemName']), $text($l['workOrderCode']), null, null, null, null, null, null,
                    $num($l['plannedQty']), $text($l['uomCode']), null, null, null, $num(bcadd($good, $ng, 6)), $num($good), $num($ng), null,
                    $text('Made on the same strokes as '.$l['itemCode'].'.'), null, null]));
            }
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
        // D-150: the same printed line as the PDF
        $writer->addRow(Row::fromValues([$text(SpkPdf::printedLine($exportedBy, $zone))]));
        $writer->addRow(Row::fromValues(['Made and remaining are read from production postings at that time; the SPK itself posts no stock.']));
        $writer->close();
    }
}
