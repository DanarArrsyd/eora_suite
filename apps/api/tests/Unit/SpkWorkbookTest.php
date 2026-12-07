<?php

declare(strict_types=1);

use App\Modules\Production\Application\SpkWorkbook;
use App\Platform\Import\XlsxFile;

// Excel SPK (doc 38 §15): quantities are numeric(18,6); a value a float cannot hold exactly is written as its exact text (Codex on #116)
it('writes typed numbers when exact and the exact decimal text otherwise', function () {
    $progress = ['goodQty' => '123456789012.123456', 'ngReworkQty' => '0.000001', 'ngRejectQty' => '0', 'scrapKg' => '0',
        'doneQty' => '123456789012.123457', 'remainingQty' => '0', 'runs' => 1, 'openRuns' => 0, 'openRunId' => null, 'openRunCode' => null, 'started' => true];
    $line = ['priority' => 1, 'itemCode' => '=HACK', 'itemName' => 'Bracket', 'workOrderCode' => 'WO-1', 'opSeq' => 10, 'opCount' => 2, 'processName' => 'Blank',
        'machineCode' => 'M-1', 'machineName' => 'Press', 'shiftCode' => null, 'sph' => '350', 'plannedQty' => '123456789012.123456', 'uomCode' => 'PCS',
        'setupMinutes' => '10', 'qcSampleMinutes' => '5', 'hours' => '2.536', 'note' => null, 'carriedFromSpk' => null, 'progress' => $progress];
    $spk = ['code' => 'SPK-X-071226-0001', 'revision' => 1, 'status' => 'RELEASED', 'productionDate' => '2026-12-07', 'workCenterCode' => 'A', 'workCenterName' => 'Line A',
        'releasedAt' => null, 'releasedByName' => null, 'reference' => null, 'hoursPerShift' => '7', 'lines' => [$line], 'machineLoad' => []];
    $path = (string) tempnam(sys_get_temp_dir(), 'spk-');
    SpkWorkbook::write($path, $spk, 'PT X', 'Tester', new DateTimeZone('Asia/Jakarta'));
    $row = collect(iterator_to_array(XlsxFile::rows($path), false))->first(fn (array $r) => in_array('WO-1', $r[1], true))[1];
    unlink($path);
    // planned and good keep all their digits; hours stay a number; text never starts a formula
    expect([$row[1], $row[10], $row[14], $row[16]])->toBe(["'=HACK", '123456789012.123456', '2.536', '123456789012.123456']);
});
