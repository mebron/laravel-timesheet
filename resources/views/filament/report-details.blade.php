<div class="timesheet-report-scroll">
    <x-filament::section :heading="__('timesheet::reports.breakdown')">
        <table class="timesheet-grid">
            <thead>
                <tr>
                    @foreach(['client', 'project', 'task', 'employee', 'duration'] as $column)
                        <th scope="col">{{ __('timesheet::ui.'.$column) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse($breakdown as $row)
                    <tr>
                        <td>{{ $row->client_name }}</td>
                        <td>{{ $row->project_name }}</td>
                        <td>{{ $row->task_name }}</td>
                        <td>#{{ $row->user_id }}</td>
                        <td>{{ \Mebron\Timesheet\Support\Duration::format((int) $row->seconds) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">{{ __('timesheet::ui.no_entries') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('timesheet::filament.report-paging', ['pager' => $breakdown, 'name' => 'breakdownPage'])
    </x-filament::section>

    <x-filament::section :heading="__('timesheet::ui.entries')">
        <ul>
            @forelse($entries as $entry)
                <li class="timesheet-entry">
                    <p>{{ $entry->work_date }} · {{ $entry->task->project->client->name }} / {{ $entry->task->project->name }} / {{ $entry->task->name }}</p>
                    <p>{{ $entry->user->getAttributes()['name'] ?? '#'.$entry->user_id }} · {{ \Mebron\Timesheet\Support\Duration::format($entry->duration_seconds) }} · {{ __('timesheet::ui.status_'.$entry->status->value) }}</p>
                    <p class="timesheet-note">{{ $entry->activity_note }}</p>
                </li>
            @empty
                <li>{{ __('timesheet::ui.no_entries') }}</li>
            @endforelse
        </ul>
        @include('timesheet::filament.report-paging', ['pager' => $entries, 'name' => 'detailsPage'])
    </x-filament::section>
</div>
