<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Archive Report</title>
    <style>
        @page { margin: 30pt 32pt 36pt; }
        body { font: 9pt "DejaVu Sans", sans-serif; color: #1e293b; }
        h1 { margin: 0 0 6pt; font-size: 20pt; color: #172554; }
        p { margin: 0 0 4pt; }
        .details { color: #475569; margin-bottom: 16pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        thead { display: table-header-group; }
        th, td { padding: 6pt; text-align: left; vertical-align: top; word-wrap: break-word; }
        th { background: #1e3a8a; color: #fff; }
        th:nth-child(1) { width: 8%; }
        th:nth-child(2) { width: 34%; }
        th:nth-child(3) { width: 14%; }
        th:nth-child(4) { width: 15%; }
        th:nth-child(5) { width: 18%; }
        th:nth-child(6) { width: 11%; }
        td { border-bottom: 0.5pt solid #cbd5e1; }
        tbody tr:nth-child(even) { background: #f1f5f9; }
    </style>
</head>
<body>
    <h1>Archive Report</h1>
    <div class="details">
        <p>Generated {{ $generatedAt->format('M j, Y H:i T') }}</p>
        <p>
            @if ($bounds)
                Archive dates: {{ $bounds[0]->format('M j, Y') }} to {{ $bounds[1]->format('M j, Y') }}
            @else
                All archive dates
            @endif
            &nbsp;|&nbsp; {{ count($records) }} {{ Str::plural('record', count($records)) }}
        </p>
    </div>

    <table>
        <thead>
            <tr>
                @foreach ($columns as $column)
                    <th scope="col">{{ $column }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($records as [$type, $title, $agency, $archivedBy, $archivedAt, $status])
                <tr>
                    <td>{{ $type }}</td>
                    <td>{{ $title }}</td>
                    <td>{{ $agency }}</td>
                    <td>{{ $archivedBy }}</td>
                    <td>{{ $archivedAt === '' ? '' : \Illuminate\Support\Carbon::parse($archivedAt)->utc()->format('Y-m-d H:i \U\T\C') }}</td>
                    <td>{{ $status }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ count($columns) }}">No archived records match the selected date range and sections.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
