<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>RIKMS System Analytics</title>
    <style>
        @page { margin: 30px 36px; }
        body { color: #1f2937; font: 10px "DejaVu Sans", sans-serif; }
        h1, h2 { color: #1e3a8a; }
        h2 { margin: 16px 0 6px; font-size: 13px; page-break-after: avoid; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border-bottom: 1px solid #e2e8f0; padding: 5px 7px; text-align: left; }
        th { background: #eff6ff; }
        .filters { color: #475569; }
    </style>
</head>
<body>
    <h1>RIKMS System Analytics</h1>
    @if ($filters)
        <p class="filters">
            @foreach ($filters as $key => $value)
                <strong>{{ str($key)->headline() }}</strong> {{ $value }}<br>
            @endforeach
        </p>
    @endif
    @foreach ($tables as $table)
        <h2>{{ $table['title'] }}</h2>
        <table>
            <thead><tr>
                @foreach ($table['headings'] as $heading)
                    <th scope="col">{{ $heading }}</th>
                @endforeach
            </tr></thead>
            <tbody>
                @forelse ($table['rows'] as $row)
                    <tr>
                        @foreach ($row as $value)
                            <td>{{ $value }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($table['headings']) }}">No matching data.</td></tr>
                @endforelse
            </tbody>
        </table>
    @endforeach
</body>
</html>
