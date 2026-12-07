<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Security Center Report</title>
    <style>
        @page { margin: 34pt 34pt 44pt; }
        body { font: 9pt "DejaVu Sans", sans-serif; color: #172433; }
        h1 { margin: 0 0 8pt; font-size: 23pt; }
        .details { color: #445466; margin: 0 0 16pt; }
        h2 { font-size: 11pt; margin: 16pt 0 6pt; }
        table { width: 100%; table-layout: fixed; border-spacing: 0; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { padding: 5pt 6pt; text-align: left; vertical-align: top; word-wrap: break-word; }
        th { background: #eaf0f7; color: #20364e; }
        td { border-bottom: 0.5pt solid #dbe4ee; }
    </style>
</head>
<body>
    <h1>Security Center Report</h1>
    <p class="details">Log range: {{ $range }} &middot; Generated {{ $generatedAt->format('Y-m-d H:i T') }}</p>
    @foreach ($sections as $section)
        <h2>{{ ucwords(strtolower($section['title'])) }}</h2>
        @if (in_array($section['title'], ['SECURITY SUMMARY', 'ACTIVE ADMIN SESSIONS'], true))
            <p class="details">Snapshot at export time</p>
        @endif
        <table>
            <thead><tr>
                @foreach ($section['headings'] as $heading)
                    <th @if ($heading === 'id') style="width: 5%" @elseif ($heading === 'severity') style="width: 9%" @elseif ($heading === 'device') style="width: 37%" @endif>{{ match ($heading) { 'id' => 'ID', 'ip_address' => 'IP address', default => ucfirst(str_replace('_', ' ', $heading)) } }}</th>
                @endforeach
            </tr></thead>
            <tbody>
                @forelse ($section['rows'] as $row)
                    <tr>
                        @foreach ($row as $index => $value)
                            <td>{{ $section['headings'][$index] === 'metric' ? ucfirst(str_replace('_', ' ', $value)) : ($value ?? '-') }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($section['headings']) }}">No matching records.</td></tr>
                @endforelse
            </tbody>
        </table>
    @endforeach
</body>
</html>
