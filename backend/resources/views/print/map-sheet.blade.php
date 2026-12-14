{{--
    Printed tax map sheet (plan Day 51), rendered to PDF by Gotenberg. Page measures are in mm.
    Inside the map, coordinates are UTM metres (y negated, as ST_AsSVG writes them), so line
    widths and text sizes are given in metres: millimetres on paper × $s['m'].
--}}
@php
    /** @var array<string, mixed> $s */
    $m = $s['m'];
    $mm = fn (float $v) => round($v * $m, 3);
    $barLabel = fn (float $metres) => $metres >= 1000 ? rtrim(rtrim(number_format($metres / 1000, 2), '0'), '.').' km' : number_format($metres).' m';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { size: {{ $s['page_w'] }}mm {{ $s['page_h'] }}mm; margin: 0; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }
    body { width: {{ $s['page_w'] }}mm; height: {{ $s['page_h'] }}mm; position: relative; font-family: "Liberation Sans", Arial, Helvetica, sans-serif; color: #1d2433; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .sheet { position: absolute; left: {{ $s['margin'] }}mm; top: {{ $s['margin'] }}mm; width: {{ $s['frame_w'] }}mm; height: {{ $s['frame_h'] + $s['title_block'] }}mm; border: 0.5mm solid #1d2433; }
    .map { position: absolute; left: 0; top: 0; width: {{ $s['frame_w'] }}mm; height: {{ $s['frame_h'] }}mm; overflow: hidden; background: #fff; }
    .map svg { display: block; }
    .tb { position: absolute; left: 0; top: {{ $s['frame_h'] }}mm; width: 100%; height: {{ $s['title_block'] }}mm; border-top: 0.5mm solid #1d2433; display: grid; grid-template-columns: 28% 30% 22% 20%; }
    .tb > div { border-left: 0.25mm solid #1d2433; padding: 2.2mm 2.6mm; overflow: hidden; }
    .tb > div:first-child { border-left: 0; }
    .who { display: flex; gap: 2.5mm; align-items: flex-start; }
    .who img { width: 15mm; height: 15mm; object-fit: contain; }
    .rep { font-size: 2.2mm; letter-spacing: 0.2mm; text-transform: uppercase; color: #5a6475; }
    .lgu { font-size: 3.6mm; font-weight: 700; margin-top: 0.6mm; }
    .office { font-size: 2.6mm; margin-top: 0.6mm; }
    .meta { font-size: 2.2mm; color: #3d4656; margin-top: 2mm; line-height: 1.45; }
    .ttl { font-size: 4.6mm; font-weight: 700; line-height: 1.15; }
    .sub { font-size: 2.8mm; margin-top: 1mm; }
    .scale { font-size: 3.4mm; font-weight: 700; margin-top: 2.4mm; }
    .note { font-size: 2mm; color: #5a6475; margin-top: 0.8mm; line-height: 1.35; }
    .lg b { display: block; font-size: 2.4mm; text-transform: uppercase; letter-spacing: 0.2mm; margin-bottom: 1.2mm; }
    .lg .row { display: flex; align-items: center; gap: 1.6mm; font-size: 2.3mm; line-height: 1; margin-bottom: 1.05mm; }
    .lg .row i { width: 4.2mm; height: 2.8mm; border: 0.2mm solid #7A6A45; flex: none; }
    .lg .row i.draft { background: #fff; border: 0.3mm dashed #8A5300; }
    .lg .row i.brgy { height: 0; border: 0; border-top: 0.5mm dashed #B42318; }
    .lg .row i.sect { height: 0; border: 0; border-top: 0.3mm dashed #1F5FAD; }
    .lg .n { margin-left: auto; color: #5a6475; }
    .lg .cols { columns: 2; column-gap: 3mm; }
    .nb { display: flex; flex-direction: column; align-items: center; gap: 2mm; }
</style>
</head>
<body>
<div class="sheet">
    <div class="map">
        <svg xmlns="http://www.w3.org/2000/svg" width="{{ $s['frame_w'] }}mm" height="{{ $s['frame_h'] }}mm" viewBox="{{ $s['view_box'] }}" preserveAspectRatio="xMidYMid meet">
            <g stroke-linejoin="round" fill-rule="evenodd">
                @foreach ($s['parcels'] as $p)
                    <path d="{{ $p['d'] }}" fill="{{ $p['fill'] }}" stroke="{{ $p['pin'] ? '#7A6A45' : '#8A5300' }}" stroke-width="{{ $mm($p['pin'] ? 0.12 : 0.2) }}" @if (! $p['pin']) stroke-dasharray="{{ $mm(0.8) }} {{ $mm(0.5) }}" @endif />
                @endforeach
            </g>
            <g fill="none" stroke="#1F5FAD" stroke-width="{{ $mm(0.3) }}" stroke-dasharray="{{ $mm(2) }} {{ $mm(1) }}">
                @foreach ($s['sections'] as $sec)
                    <path d="{{ $sec['d'] }}" />
                @endforeach
            </g>
            <g fill="none" stroke="#B42318" stroke-width="{{ $mm(0.55) }}" stroke-dasharray="{{ $mm(3) }} {{ $mm(1) }} {{ $mm(0.6) }} {{ $mm(1) }}">
                @foreach ($s['barangays'] as $b)
                    <path d="{{ $b['d'] }}" />
                @endforeach
            </g>
            <g font-family="Liberation Sans, Arial, sans-serif" text-anchor="middle" dominant-baseline="central" paint-order="stroke" stroke="#fff" stroke-linejoin="round">
                @foreach ($s['parcels'] as $p)
                    @if ($p['label'])
                        <text x="{{ round($p['lx'], 2) }}" y="{{ round($p['ly'], 2) }}" font-size="{{ $mm(1.9) }}" stroke-width="{{ $mm(0.35) }}" fill="#3d3420">{{ $p['label'] }}</text>
                    @endif
                @endforeach
                @foreach ($s['barangays'] as $b)
                    @if ($b['lx'] !== null)
                        <text x="{{ round($b['lx'], 2) }}" y="{{ round($b['ly'], 2) }}" font-size="{{ $mm(3.2) }}" font-weight="700" letter-spacing="{{ $mm(0.3) }}" stroke-width="{{ $mm(0.8) }}" fill="#B42318">{{ mb_strtoupper($b['name']) }}</text>
                    @endif
                @endforeach
            </g>
        </svg>
    </div>

    <div class="tb">
        <div>
            <div class="who">
                @if ($logo)
                    <img src="{{ $logo }}" alt="">
                @endif
                <div>
                    <div class="rep">Republic of the Philippines</div>
                    <div class="lgu">{{ $lgu->name }}</div>
                    @if ($lgu->office_name)
                        <div class="office">{{ $lgu->office_name }}</div>
                    @endif
                </div>
            </div>
            <div class="meta">
                Printed {{ $printedAt->format('F j, Y g:i A') }} by {{ $printedBy }}<br>
                For tax mapping and reference only; not a survey plan. Areas and positions come from the tax map, not from a relocation survey.
            </div>
        </div>
        <div>
            <div class="ttl">{{ $title }}</div>
            @if ($subtitle)
                <div class="sub">{{ $subtitle }}</div>
            @endif
            <div class="scale">Scale 1:{{ number_format($s['scale']) }}</div>
            <div class="note">On {{ $s['paper_label'] }} paper, printed at actual size (100%, not “fit to page”).</div>
            <div class="note">{{ number_format(count($s['parcels'])) }} parcels · UTM zone {{ $s['zone'] }}N (WGS 84) · centre {{ number_format($s['centre']['lat'], 5) }}° N, {{ number_format($s['centre']['lng'], 5) }}° E</div>
        </div>
        <div class="lg">
            <b>{{ $s['legend_title'] }}</b>
            <div class="{{ count($s['legend']) > 5 ? 'cols' : '' }}">
                @foreach ($s['legend'] as $l)
                    <div class="row"><i style="background: {{ $l['color'] }}"></i>{{ $l['label'] }}<span class="n">{{ number_format($l['count']) }}</span></div>
                @endforeach
                <div class="row"><i class="draft"></i>Draft, no PIN</div>
                @if (count($s['barangays']))
                    <div class="row"><i class="brgy"></i>Barangay boundary</div>
                @endif
                @if (count($s['sections']))
                    <div class="row"><i class="sect"></i>Tax map section</div>
                @endif
            </div>
        </div>
        <div class="nb">
            <svg width="12mm" height="17mm" viewBox="0 0 12 17" xmlns="http://www.w3.org/2000/svg" aria-label="North arrow">
                <text x="6" y="3.6" text-anchor="middle" font-size="4" font-weight="700" font-family="Liberation Sans, Arial, sans-serif" fill="#1d2433">N</text>
                <polygon points="6,4.6 10,16.4 6,13.6" fill="#1d2433" />
                <polygon points="6,4.6 2,16.4 6,13.6" fill="#fff" stroke="#1d2433" stroke-width="0.35" />
            </svg>
            @php $seg = $s['bar_mm'] / 4; @endphp
            <svg width="{{ round($s['bar_mm'] + 8, 2) }}mm" height="10mm" viewBox="-4 0 {{ round($s['bar_mm'] + 8, 2) }} 10" xmlns="http://www.w3.org/2000/svg" aria-label="Scale bar">
                @for ($i = 0; $i < 4; $i++)
                    <rect x="{{ round($i * $seg, 3) }}" y="1" width="{{ round($seg, 3) }}" height="1.6" fill="{{ $i % 2 ? '#fff' : '#1d2433' }}" stroke="#1d2433" stroke-width="0.25" />
                @endfor
                <g font-size="2.2" font-family="Liberation Sans, Arial, sans-serif" fill="#1d2433" text-anchor="middle">
                    <text x="0" y="6">0</text>
                    <text x="{{ round($s['bar_mm'] / 2, 3) }}" y="6">{{ $barLabel($s['bar_m'] / 2) }}</text>
                    <text x="{{ round($s['bar_mm'], 3) }}" y="6">{{ $barLabel($s['bar_m']) }}</text>
                </g>
            </svg>
            <div class="note" style="text-align:center">Grid north</div>
        </div>
    </div>
</div>
</body>
</html>
