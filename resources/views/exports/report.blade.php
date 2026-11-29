<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('timesheet::reports.title') }}</title>
    <style>
        @page { margin: 38pt 40pt 44pt; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; color: #152532; line-height: 1.35; }
        h1 { font-size: 23pt; margin: 0 0 4pt; }
        h2 { font-size: 13pt; margin: 17pt 0 8pt; }
        p { margin: 0; }
        .range { color: #455766; }
        .totals { margin-top: 14pt; width: 100%; border-collapse: collapse; }
        .totals td { width: 25%; padding: 8pt; background: #eaf2f4; vertical-align: top; }
        .totals strong { display: block; color: #143b4e; font-size: 15pt; }
        .totals span { font-size: 8pt; }
        article { border-top: 1pt solid #ccd7dc; padding: 7pt 0; }
        .compact { page-break-inside: avoid; }
        .heading { font-size: 10pt; font-weight: bold; page-break-after: avoid; }
        .meta { color: #455766; margin-top: 2pt; page-break-after: avoid; }
        .note { margin-top: 3pt; white-space: pre-wrap; word-wrap: break-word; }
    </style>
</head>
<body>
    <h1>{{ __('timesheet::reports.title') }}</h1>
    <p class="range">{{ $snapshot->filters->from }} - {{ $snapshot->filters->to }}</p>
    <table class="totals">
        <tr>
            @foreach(['total' => $snapshot->totalSeconds, 'external' => $snapshot->externalSeconds(), 'internal' => $snapshot->internalSeconds] as $kind => $seconds)
                <td>
                    <strong>{{ \Mebron\Timesheet\Support\Duration::format($seconds) }}</strong>
                    <span>{{ __('timesheet::reports.'.$kind) }}</span>
                </td>
            @endforeach
            <td>
                <strong>{{ $snapshot->distinctStaff }}</strong>
                <span>{{ __('timesheet::reports.distinct_staff') }}</span>
            </td>
        </tr>
    </table>

    <h2>{{ __('timesheet::ui.entries') }}</h2>
    @forelse($snapshot->entries as $entry)
        <article @class(['compact' => mb_strlen($entry->activity_note) <= 500 && substr_count($entry->activity_note, "\n") <= 5])>
            <p class="heading">{{ $entry->task->project->client->name }} / {{ $entry->task->project->name }} / {{ $entry->task->name }}</p>
            <p class="meta">{{ $entry->work_date }} · {{ $entry->user?->getAttributes()['name'] ?? '#'.$entry->user_id }} · {{ \Mebron\Timesheet\Support\Duration::format($entry->duration_seconds) }} · {{ __('timesheet::ui.status_'.$entry->status->value) }}</p>
            <p class="note">{{ $entry->activity_note }}</p>
        </article>
    @empty
        <p>{{ __('timesheet::ui.no_entries') }}</p>
    @endforelse
</body>
</html>
