<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 38pt 40pt 44pt; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #152532; line-height: 1.35; }
        h1 { font-size: 20pt; margin: 0 0 4pt; }
        p { margin: 0; }
        .range { color: #455766; margin-bottom: 10pt; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; background: #eaf2f4; color: #143b4e; padding: 4pt; }
        td { border-top: 1pt solid #ccd7dc; padding: 4pt; vertical-align: top; word-wrap: break-word; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    @if($filters->from !== null || $filters->to !== null)
        <p class="range">{{ $filters->from }} - {{ $filters->to }}</p>
    @endif
    <table>
        <thead>
            <tr>@foreach($columns as $column)<th>{{ $column }}</th>@endforeach</tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($columns) }}">{{ __('timesheet::ui.no_entries') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
