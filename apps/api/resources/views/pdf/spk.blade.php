{{-- SPK per Line as a printed A4 landscape document (doc 38 slice 4, D-150). Rendered by dompdf: inline CSS, DejaVu Sans. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $code }}</title>
<style>
  @page { margin: 14mm 10mm 16mm 10mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #111827; }
  .head { width: 100%; border-bottom: 1.2pt solid #172554; padding-bottom: 6pt; margin-bottom: 8pt; }
  .head td { vertical-align: middle; }
  .logo { max-height: 42pt; max-width: 260pt; }
  .company { font-size: 10pt; font-weight: bold; color: #172554; }
  .title { font-size: 14pt; font-weight: bold; text-align: right; color: #172554; }
  .sub { text-align: right; color: #374151; }
  table.facts { width: 100%; margin-bottom: 8pt; }
  table.facts th { text-align: left; font-weight: normal; color: #4b5563; width: 13%; padding: 1pt 4pt 1pt 0; }
  table.facts td { font-weight: bold; width: 20%; padding: 1pt 8pt 1pt 0; }
  table.grid { width: 100%; border-collapse: collapse; margin-bottom: 8pt; }
  table.grid th { background: #e8eefc; color: #172554; font-weight: bold; text-align: left; border: 0.5pt solid #9ca3af; padding: 3pt; }
  table.grid td { border: 0.5pt solid #9ca3af; padding: 3pt; vertical-align: top; }
  table.grid td.n, table.grid th.n { text-align: right; }
  .muted { color: #6b7280; font-size: 7.5pt; }
  .over { color: #b91c1c; font-weight: bold; }
  h2 { font-size: 9.5pt; color: #172554; margin: 6pt 0 3pt 0; }
  table.sign { width: 100%; border-collapse: collapse; margin-top: 10pt; page-break-inside: avoid; }
  table.sign td { border: 0.5pt solid #9ca3af; width: 33.3%; padding: 4pt; height: 52pt; vertical-align: top; }
  table.sign .role { font-weight: bold; }
  table.sign .name { margin-top: 34pt; color: #6b7280; font-size: 7.5pt; }
  .footer { position: fixed; bottom: -11mm; left: 0; right: 0; font-size: 7pt; color: #4b5563; border-top: 0.5pt solid #d1d5db; padding-top: 2pt; }
  .watermark { position: fixed; top: 38%; left: 0; right: 0; text-align: center; font-size: 96pt; font-weight: bold;
               color: #b91c1c; opacity: 0.12; transform: rotate(-24deg); }
</style>
</head>
<body>
@if ($watermark)
  <div class="watermark">{{ $watermark }}</div>
@endif
<div class="footer">{{ $printed }}</div>

<table class="head"><tr>
  <td>
    @if ($logo)
      <img class="logo" src="data:image/png;base64,{{ $logo }}" alt="">
    @else
      <span class="company">{{ $company }}</span>
    @endif
  </td>
  <td>
    <div class="title">SPK — production order per line</div>
    <div class="sub">{{ $company }}</div>
  </td>
</tr></table>

<table class="facts">
  <tr><th>SPK number</th><td>{{ $code }}</td><th>Line</th><td>{{ $spk['workCenterCode'] }} · {{ $spk['workCenterName'] }}</td><th>Status</th><td>{{ $status }}</td></tr>
  <tr><th>Production date</th><td>{{ $productionDate }}</td><th>Released</th><td>{{ $released }}</td><th>Reference</th><td>{{ $spk['reference'] ?? '—' }}</td></tr>
  @if ($spk['revisionReason'] ?? null)
    <tr><th>Why revised</th><td colspan="5">{{ $spk['revisionReason'] }}</td></tr>
  @endif
</table>

<table class="grid">
  <thead><tr>
    <th>Pri.</th><th>Part</th><th>Work order</th><th>Op</th><th>Process</th><th>Machine</th><th>Shift</th>
    <th class="n">SPH</th><th class="n">Planned</th><th class="n">Hours</th><th class="n">Made</th><th class="n">Remaining</th><th>Note</th><th>Actual time</th><th>Remark</th>
  </tr></thead>
  <tbody>
  @forelse ($spk['lines'] as $l)
    <tr>
      <td class="n">{{ $l['priority'] }}</td>
      <td>{{ $l['itemCode'] }}<div class="muted">{{ $l['itemName'] }}</div></td>
      <td>{{ $l['workOrderCode'] }}</td>
      <td>{{ $l['opSeq'] }}<div class="muted">of {{ $l['opCount'] }}</div></td>
      <td>{{ $l['processName'] }}</td>
      <td>{{ $l['machineCode'] }}<div class="muted">{{ $l['machineName'] }}</div></td>
      <td>{{ $l['shiftCode'] ?? '—' }}</td>
      <td class="n">{{ $l['sph'] ?? 'n/c' }}</td>
      <td class="n">{{ $l['plannedQty'] }} {{ $l['uomCode'] }}</td>
      <td class="n">{{ $l['hours'] ?? 'n/c' }}</td>
      <td class="n">{{ $l['progress']['doneQty'] }}</td>
      <td class="n">{{ $l['progress']['remainingQty'] }}</td>
      <td>{{ $l['note'] }}@if ($l['carriedFromSpk'])<div class="muted">carried over from {{ $l['carriedFromSpk'] }}</div>@endif</td>
      <td></td><td></td>
    </tr>
  @empty
    <tr><td colspan="15" class="muted">No lines planned.</td></tr>
  @endforelse
  </tbody>
</table>

@if (count($spk['machineLoad']))
  <h2>Machine load</h2>
  <table class="grid">
    <thead><tr><th>Machine</th><th>Shift</th><th class="n">Planned (h)</th><th class="n">Capacity (h)</th><th class="n">Balance (h)</th><th></th></tr></thead>
    <tbody>
    @foreach ($spk['machineLoad'] as $m)
      @foreach ($m['shifts'] as $s)
        <tr>
          <td>{{ $m['machineCode'] }} · {{ $m['machineName'] }}</td>
          <td>{{ $s['shiftCode'] ?? 'No shift' }}</td>
          <td class="n">{{ $s['hours'] }}</td>
          <td class="n">{{ $s['capacityHours'] ?? '—' }}</td>
          <td class="n">{{ $s['balanceHours'] ?? '—' }}</td>
          <td>@if ($s['overloaded'])<span class="over">Over capacity</span>@endif</td>
        </tr>
      @endforeach
    @endforeach
    </tbody>
  </table>
@endif

<table class="sign"><tr>
  <td><div class="role">Prepared by (PPIC)</div><div class="name">Name / date</div></td>
  <td><div class="role">Received by (Production)</div><div class="name">Name / date</div></td>
  <td><div class="role">Acknowledged by (HR)</div><div class="name">Name / date</div></td>
</tr></table>
</body>
</html>
