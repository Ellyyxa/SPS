<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>SPS — {{ $report['title'] }}</title>
    <style>
        body{font:14px/1.5 Arial,sans-serif;color:#172033;margin:0;background:#f4f0fa}
        main{max-width:960px;margin:24px auto;padding:28px;background:white}
        .print-actions{display:flex;flex-wrap:wrap;gap:16px;align-items:center;margin-bottom:24px}
        button,a{font:inherit;color:#542a88}button{padding:10px 16px;border:1px solid #542a88;border-radius:6px;background:white;cursor:pointer}
        h1,h2,h3{color:#542a88}h2{font-size:23px}h3{margin-top:24px;font-size:16px}
        .report-metadata{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
        dt{font-weight:bold}dd{margin:0;overflow-wrap:anywhere}
        .report-metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:20px 0}
        .report-metrics>div{padding:12px;background:#f4f0fa;border:1px solid #ddd3eb}
        .report-metrics h3{font-size:13px;margin:0}.report-metrics p{font-size:22px;font-weight:bold;margin:8px 0 0}
        table{width:100%;border-collapse:collapse}th,td{padding:9px;border:1px solid #ddd;text-align:left;overflow-wrap:anywhere}
        thead{background:#f4f0fa;display:table-header-group}tr{break-inside:avoid}h3{break-after:avoid}
        .report-notice{padding:12px;border-left:3px solid #542a88;background:#f4f0fa}
        .report-definitions{font-size:12px}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}
        @media(max-width:600px){main{margin:0;padding:16px}.report-metrics,.report-metadata{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @page{size:A4;margin:15mm}
        @media print{body{background:white}main{margin:0;padding:0;max-width:none}.print-actions{display:none}a{color:inherit}.report-metrics>div{background:white}}
    </style>
</head>
<body>
<main>
    @if (config('demo_mode.enabled'))
        <p class="report-notice"><strong>DEMO DATA — SYNTHETIC ONLY.</strong> This report is generated from fictitious demonstration activity. It is not official student, counselling or productivity data.</p>
    @endif
    <nav class="print-actions" aria-label="Print actions">
        <button type="button" data-report-print>Print / Save as PDF</button>
        <a href="{{ $previewUrl ?? route('admin.reports.index', $report['filters']) }}">Back to report preview</a>
        <span>Choose “Save as PDF” in your browser print dialog.</span>
    </nav>
    <h1>SPS — Student Monitoring</h1>
    @include($reportBody ?? 'admin.reports.partials.report')
</main>
<script src="{{ asset('js/admin-report-print.js') }}" defer></script>
</body>
</html>
