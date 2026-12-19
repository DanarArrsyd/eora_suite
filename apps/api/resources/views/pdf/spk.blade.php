{{-- SPK per Line printed in the shape of the factory's SPK LINE form (doc 38 §16, D-150): A4 landscape, Helvetica,
     every cell on one line (long text is cut, never wrapped). Rendered by dompdf: inline CSS only. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $code }}</title>
<style>
  @page { margin: 8mm 6mm 12mm 6mm; }
  * { font-family: Helvetica, Arial, sans-serif; }
  body { font-size: 6.4pt; color: #111; }
  table { border-collapse: collapse; }
  td, th { white-space: nowrap; overflow: hidden; padding: 1.6pt 2pt; }
  .b td, .b th { border: 0.5pt solid #333; }
  .c { text-align: center; } .r { text-align: right; } .l { text-align: left; }
  .bold { font-weight: bold; }
  .yellow { background: #fff200; } .orange { background: #ffc000; } .red { background: #ff3b30; color: #fff; }
  .green { background: #c6efce; } .grey { background: #e7e6e6; } .blue { background: #dde6f6; }
  .hand { background: #fff; }
  /* header block */
  table.title { width: 100%; margin-bottom: 4pt; }
  table.title td { vertical-align: middle; }
  .logo { max-height: 26pt; max-width: 150pt; }
  table.form { width: 132mm; }
  table.form td { font-size: 7pt; }
  .formtitle { font-size: 8pt; font-weight: bold; text-align: center; }
  .linebox { font-size: 10pt; font-weight: bold; text-align: center; }
  /* main grid */
  table.grid { width: 100%; table-layout: fixed; }
  table.grid th { font-weight: bold; text-align: center; font-size: 5.6pt; white-space: normal; line-height: 1.05; }
  table.grid td.mach { text-align: center; font-weight: bold; }
  tr.ruler td { height: 0; padding: 0; border: none; font-size: 0; line-height: 0; }
  /* bottom */
  table.bottom { width: 100%; margin-top: 6pt; table-layout: fixed; }
  table.bottom > tr > td, table.bottom > tbody > tr > td { vertical-align: top; padding: 0 4pt 0 0; }
  .note { border: 0.5pt solid #333; height: 70pt; width: 100%; white-space: normal; vertical-align: top; }
  .chart { border: 0.5pt solid #333; padding: 3pt; }
  .bar { position: relative; height: {{ 3 * 22 }}pt; }
  .footer { position: fixed; bottom: -8mm; left: 0; right: 0; font-size: 6.5pt; color: #444; border-top: 0.5pt solid #bbb; padding-top: 2pt; }
  .watermark { position: fixed; top: 34%; left: 0; right: 0; text-align: center; font-size: 110pt; font-weight: bold;
               color: #c00000; opacity: 0.12; transform: rotate(-20deg); }
  .sign td { border: 0.5pt solid #333; text-align: center; }
</style>
</head>
<body>
@if ($watermark)
  <div class="watermark">{{ $watermark }}</div>
@endif
<div class="footer">{{ $printed }}</div>

{{-- header: logo, the form box (title, day/date, SPK number, LINE) --}}
<table class="title"><tr>
  <td style="width: 34%;">
    @if ($logo)
      <img class="logo" src="data:image/png;base64,{{ $logo }}" alt="">
    @else
      <span class="bold" style="font-size: 9pt;">{{ $company }}</span>
    @endif
  </td>
  <td>
    <table class="form b">
      <tr><td colspan="3" class="formtitle">PRODUCTION WORK ORDER (SPK) — STAMPING</td></tr>
      <tr><td style="width: 30mm;">DAY / DATE</td><td style="width: 52mm;">{{ $day }}</td>
          <td rowspan="2" class="linebox yellow">{{ strtoupper($spk['workCenterName'] ?: $spk['workCenterCode']) }}</td></tr>
      <tr><td>SPK NO.</td><td>{{ $code }}@if ($spk['reference'] ?? null) &nbsp;·&nbsp; ref {{ $spk['reference'] }}@endif</td></tr>
    </table>
  </td>
  <td class="r" style="width: 24%; font-size: 6.5pt; color: #333;">
    {{ $company }}<br>
    Status: <span class="bold">{{ $status }}</span>@if ($released !== '—') &nbsp;·&nbsp; released {{ $released }}@endif
  </td>
</tr></table>

@php
  // a block holds at most 12 machines, fewer when codes are long: each code must fit its cell at the 3.2pt floor
  $longest = max(1, ...array_map(fn (array $c) => mb_strlen($c['code']), array_values($columns) ?: [['code' => 'x']]));
  $perBlock = max(1, min(12, intdiv(183, (int) ceil($longest * 0.68 * 3.2 + 4))));
  $blocks = array_chunk($columns, $perBlock, true);
  // a machine code in a block cell: the font shrinks until the code fits the cell (block area ≈ 235pt less its label column)
  $codeFit = function (string $code, int $n, float $base, float $area, float $em): string {
      $size = min($base, ($area / max(1, $n) - 4) / (max(1, mb_strlen($code)) * $em));

      return 'font-size: '.number_format(max(3.2, $size), 1).'pt;';
  };
  // column weights of the form (owner 2026-12-08: priority, act time, act OT, cycle, need and problem left out of the PDF);
  // a machine column is at most 3.6 %, the other columns share the rest in proportion
  $fixed = ['conv' => 3.0, 'id' => 4.6, 'name' => 12.2, 'pno' => 7.4, 'op' => 3.0, 'proc' => 8.0, 'mid' => 2.6, 'mname' => 6.6, 'sph' => 2.4,
            'qty' => 3.2, 'mat' => 4.6, 'aqty' => 2.9, 'pot' => 2.5, 'sact' => 2.5, 'dies' => 2.6, 'qc' => 2.6];
  // the MACH. column grows for long machine codes, so a code fits at the 4pt floor of the text cells
  $fixed['mid'] = max($fixed['mid'], round(($longest * 0.6 * 4.0 + 6) / 785 * 100, 2));
  // machine columns never take more than 40 % together, so the other columns always keep at least 60 %
  $mc = count($columns);
  $machW = $mc > 0 ? min(3.6, max(2.4, 30 / $mc), 40 / $mc) : 0;
  // more planned machines than a row can label (SpkPdf::MAX_MACHINE_COLUMNS), or codes too long for a column at 3.8pt bold:
  // the grid shows one TIME (h) column, the machine code stays in MACH.; capacity table and chart go in blocks
  $compact = $mc > \App\Modules\Production\Application\SpkPdf::MAX_MACHINE_COLUMNS || ($mc > 0 && $longest * 0.68 * 3.8 + 4 > $machW / 100 * 785);
  $gridCols = $compact ? ['__time' => ['code' => 'TIME (h)', 'name' => '']] : $columns;
  $mc = count($gridCols);
  $machW = $compact ? 4.0 : $machW;
  $widthScale = (100 - $mc * $machW) / array_sum($fixed);
  $fixed = array_map(fn (float $w) => round($w * $widthScale, 2), $fixed);
@endphp
@php
  // no wrapping: a long text shrinks its font to fit the cell (A4 landscape ≈ 785pt of table width, Helvetica ≈ 0.6em a character)
  $fit = function (?string $text, string $key) use ($fixed): string {
      $len = mb_strlen((string) $text);
      if ($len === 0) {
          return '';
      }
      $size = min(6.4, ($fixed[$key] / 100 * 785 - 4) / ($len * 0.6));

      return $size < 6.4 ? 'font-size: '.number_format(max(4.0, $size), 1).'pt;' : '';
  };
  // a header may wrap between words, never inside one: its longest word sets the font (bold ≈ 0.68em a character)
  $hfit = function (string $label, float $width): string {
      $word = max(array_map('mb_strlen', explode(' ', $label)));
      $size = min(5.6, ($width / 100 * 785 - 4) / ($word * 0.68));

      return $size < 5.6 ? 'font-size: '.number_format(max(3.8, $size), 1).'pt;' : '';
  };
  // a line that makes two parts prints them one below the other, both at the size the longer one needs
  $two = function (array $l, string $field, string $key) use ($fit): string {
      $first = (string) ($l[$field] ?? '');
      if (! isset($l['second'])) {
          return '<span style="'.$fit($first, $key).'">'.e($first).'</span>';
      }
      $below = (string) ($l['second'][$field] ?? '');
      $style = $fit(mb_strlen($below) > mb_strlen($first) ? $below : $first, $key);

      return '<span style="'.$style.'">'.e($first === '' ? '—' : $first).'<br>'.e($below === '' ? '—' : $below).'</span>';
  };
  $order = ['conv', 'id', 'name', 'pno', 'op', 'proc', 'mid', 'mname', 'sph', 'qty', 'mat', 'aqty', 'pot', 'sact', 'dies', 'qc'];
@endphp
<table class="grid b">
  <thead>
    {{-- a fixed-layout table takes its column widths from its first row: an invisible ruler row --}}
    <tr class="ruler">
      @foreach ($order as $k)<td style="width: {{ $fixed[$k] }}%;"></td>@endforeach
      @foreach ($gridCols as $c)<td style="width: {{ $machW }}%;"></td>@endforeach
    </tr>
    <tr>
      <th colspan="9" class="grey"></th>
      <th class="orange">PLAN</th><th class="orange">MAT'L</th>
      <th colspan="3" class="green">ACTUAL PRODUCTION</th>
      <th colspan="2" class="red" style="{{ $hfit('CHANGEOVER', $fixed['dies'] + $fixed['qc']) }}">CHANGEOVER</th>
      @if ($mc)<th colspan="{{ $mc }}" class="yellow" style="{{ $compact ? $hfit('PROC. + C/O', $machW) : '' }}">{{ $compact ? 'PROC. + C/O' : 'PROCESS TIME + CHANGEOVER (h)' }}</th>@endif
    </tr>
    @php
      $heads = ['conv' => 'CONV PCS', 'id' => 'ID PART', 'name' => 'PART NAME', 'pno' => 'PART NO', 'op' => 'OP', 'proc' => 'PROCESS', 'mid' => 'MACH.',
                'mname' => 'MACHINE NAME', 'sph' => 'SPH', 'qty' => 'QTY SPK', 'mat' => "MAT'L", 'aqty' => 'ACT QTY',
                'pot' => 'PLAN OT', 'sact' => 'SPH ACT', 'dies' => 'DIE SET', 'qc' => 'QC SMPL'];
    @endphp
    <tr class="blue">
      @foreach ($heads as $k => $label)<th style="width: {{ $fixed[$k] }}%; {{ $hfit($label, $fixed[$k]) }}">{{ $label }}</th>@endforeach
      @foreach ($gridCols as $c)<th style="width: {{ $machW }}%; {{ $hfit($c['code'], $machW) }}">{{ $c['code'] }}</th>@endforeach
    </tr>
  </thead>
  <tbody>
  @forelse ($lines as $l)
    <tr>
      <td class="c" style="{{ $fit($l['conv'] ?? null, 'conv') }}">{{ $l['conv'] ?? '' }}</td>
      <td>{!! $two($l, 'itemCode', 'id') !!}</td>
      <td>{!! $two($l, 'itemName', 'name') !!}</td>
      <td>{!! $two($l, 'partNo', 'pno') !!}</td>
      <td class="c">OP {{ $l['opSeq'] }}</td>
      <td style="{{ $fit($l['processName'], 'proc') }}">{{ $l['processName'] }}</td>
      <td class="c" style="{{ $fit($l['machineCode'], 'mid') }}">{{ $l['machineCode'] }}</td>
      <td style="{{ $fit($l['machineName'], 'mname') }}">{{ $l['machineName'] }}</td>
      <td class="r">{{ $l['sph'] ?? 'n/c' }}</td>
      <td class="r bold">{!! $two($l, 'plannedQty', 'qty') !!}</td>
      <td class="r" style="{{ $fit($l['material'] ?? null, 'mat') }}">{{ $l['material'] ?? '' }}</td>
      <td class="r">{{ $l['progress']['doneQty'] === '0' ? '' : $l['progress']['doneQty'] }}</td>
      <td class="hand"></td><td class="hand"></td>
      <td class="r">{{ $l['setupMinutes'] }}</td>
      <td class="r">{{ $l['qcSampleMinutes'] }}</td>
      @foreach ($gridCols as $id => $c)
        @php $mine = $compact || $id === (string) $l['machineId']; @endphp
        <td class="mach {{ $mine && $l['round'] !== null ? 'yellow' : '' }}">{{ $mine ? ($l['round'] ?? 'n/c') : '' }}</td>
      @endforeach
    </tr>
  @empty
    <tr><td colspan="{{ 16 + $mc }}" class="c">No lines planned.</td></tr>
  @endforelse
    <tr class="grey">
      <td colspan="16" class="r bold">USED CAPACITY (h)</td>
      @if ($compact)
        <td class="mach">{{ array_sum(array_column($capacity, 'used')) }}</td>
      @else
        @foreach ($columns as $id => $c)<td class="mach">{{ $capacity[$id]['used'] }}</td>@endforeach
      @endif
    </tr>
  </tbody>
</table>

{{-- bottom: note, capacity per machine, chart, absent operators, signatures --}}
<table class="bottom"><tr>
  <td style="width: 16%;">
    <table class="b" style="width: 100%;"><tr><td class="bold c" style="width: 18%;">NOTE</td>
      <td class="note">{{ $spk['note'] ?? '' }}</td></tr></table>
  </td>
  <td style="width: 30%;">
    {{-- a line with many machines: the machine table and chart use a smaller font, never a wrapped one --}}
    @foreach ($blocks as $block)
    <table class="b" style="width: 100%;{{ count($block) > 6 ? ' font-size: 5.4pt;' : '' }}{{ $loop->first ? '' : ' margin-top: 3pt;' }}">
      <tr class="blue"><th class="l" style="width: 44pt;">MACHINE</th>@foreach ($block as $c)<th style="{{ $codeFit($c['code'], count($block), count($block) > 6 ? 5.4 : 6.4, 235 - 44 - 8, 0.68) }}">{{ $c['code'] }}</th>@endforeach</tr>
      @foreach (['capacity' => 'CAPACITY', 'used' => 'USED', 'balance' => 'BALANCE', 'one' => 'CAP 1 SHIFT', 'two' => 'CAP 2 SHIFT'] as $k => $label)
        <tr><td>{{ $label }}</td>
          @foreach ($block as $id => $c)
            @php $v = $capacity[$id][$k]; @endphp
            <td class="r {{ $k === 'balance' && $v !== null && $v < 0 ? 'bold' : '' }}" style="{{ $k === 'balance' && $v !== null && $v < 0 ? 'color:#c00000;' : '' }}">{{ $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.') }}</td>
          @endforeach
        </tr>
      @endforeach
    </table>
    @endforeach
  </td>
  <td style="width: 30%;">
    <div class="chart">
      <div class="bold c" style="font-size: 7.5pt; margin-bottom: 2pt;">CHART {{ strtoupper($spk['workCenterName'] ?: $spk['workCenterCode']) }}</div>
      @php $h = count($blocks) > 1 ? 40 : 66; $unit = $h / $scale; @endphp
      @foreach ($blocks as $block)
      <table style="width: 100%;{{ $loop->first ? '' : ' margin-top: 3pt;' }}"><tr>
        <td style="width: 14pt; vertical-align: bottom;">
          <div style="position: relative; width: 14pt; height: {{ $h }}pt;">
            @for ($g = $scale; $g >= 0; $g -= max(1, intdiv($scale, 3)))
              <div style="position: absolute; bottom: {{ $g * $unit - 3 }}pt; right: 1pt; font-size: 5.5pt;">{{ $g }}</div>
            @endfor
          </div>
        </td>
        @foreach ($block as $id => $c)
          @php
            $used = (float) $capacity[$id]['used'];
            $cap = (float) ($capacity[$id]['capacity'] ?? 0);
            $bal = max(0.0, $cap - $used);
            $one = $capacity[$id]['one'];
            $two = $capacity[$id]['two'];
          @endphp
          <td style="vertical-align: bottom; text-align: center;">
            <div style="position: relative; height: {{ $h }}pt; border-bottom: 0.5pt solid #333;">
              <div style="position: absolute; bottom: 0; left: 22%; width: 56%; height: {{ min($used, $scale) * $unit }}pt; background: #4f81bd;"></div>
              <div style="position: absolute; bottom: {{ min($used, $scale) * $unit }}pt; left: 22%; width: 56%; height: {{ min($bal, max(0, $scale - $used)) * $unit }}pt; background: #fff2a8; border: 0.3pt solid #c9b200;"></div>
              @if ($one !== null)<div style="position: absolute; bottom: {{ min($one, $scale) * $unit }}pt; left: 0; right: 0; border-top: 0.8pt solid #111;"></div>@endif
              @if ($two !== null)<div style="position: absolute; bottom: {{ min($two, $scale) * $unit }}pt; left: 0; right: 0; border-top: 0.8pt dashed #555;"></div>@endif
            </div>
            <div style="{{ $codeFit($c['code'], count($block), 5.5, 235 - 14 - 12, 0.6) }} margin-top: 1pt;">{{ $c['code'] }}</div>
          </td>
        @endforeach
      </tr></table>
      @endforeach
      <div style="font-size: 5.5pt; margin-top: 2pt;">
        <span style="background: #fff2a8; border: 0.3pt solid #c9b200;">&nbsp;&nbsp;&nbsp;</span> BALANCE &nbsp;
        <span style="background: #4f81bd;">&nbsp;&nbsp;&nbsp;</span> USED &nbsp;
        <span style="border-top: 0.8pt solid #111;">&nbsp;&nbsp;&nbsp;&nbsp;</span> CAP 1 SHIFT &nbsp;
        <span style="border-top: 0.8pt dashed #555;">&nbsp;&nbsp;&nbsp;&nbsp;</span> CAP 2 SHIFT
      </div>
    </div>
  </td>
  <td style="width: 24%;">
    <table class="b" style="width: 100%;">
      <tr><td colspan="3" class="yellow bold c">ABSENT OPERATORS</td></tr>
      @foreach (['SHIFT 1', 'SHIFT 2', 'SHIFT 3'] as $sh)
        <tr><td style="width: 34%;">{{ $sh }}</td><td style="width: 33%; height: 11pt;"></td><td style="width: 33%;" class="c">PERSONS</td></tr>
      @endforeach
    </table>
    <table class="b sign" style="width: 100%; margin-top: 5pt; table-layout: fixed; font-size: 5.6pt;">
      <tr class="ruler"><td style="width: 24%;"></td><td style="width: 19%;"></td><td style="width: 19%;"></td><td style="width: 38%;"></td></tr>
      <tr><td>PREPARED BY</td><td colspan="2">RECEIVED BY</td><td>ACKNOWLEDGED BY</td></tr>
      <tr><td style="height: 22pt;"></td><td></td><td></td><td></td></tr>
      <tr><td>PPIC</td><td colspan="2">PRODUCTION</td><td>HR</td></tr>
    </table>
  </td>
</tr></table>
</body>
</html>
