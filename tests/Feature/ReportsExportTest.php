<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Data\ReportFilters;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Enums\ExportFormat;
use Mebron\Timesheet\Enums\ReportGrouping;
use Mebron\Timesheet\Enums\ReportPeriod;
use Mebron\Timesheet\Exports\ReportDownload;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ReportService;
use Mebron\Timesheet\Tests\RecordsFixture;

it('downloads a scoped XLSX with identical totals, typed text and private file cleanup', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $manager = $fixture->employee();
        $employee = $fixture->employee();
        $task = $fixture->task();
        $other = $fixture->task('PRIVATE');
        $project = $task->project()->firstOrFail();
        $project->users()->attach($manager);
        $note = '=SUM(11,12)';
        foreach ([[$task, 699, $note], [$other, 9000, 'Private outside activity']] as [$rowTask, $seconds, $activity]) {
            (new TimeEntry)->forceFill([
                'user_id' => $employee->getKey(), 'task_id' => $rowTask->getKey(), 'work_date' => '2026-01-03',
                'duration_seconds' => $seconds, 'entry_type' => EntryType::Manual, 'status' => EntryStatus::Approved,
                'activity_note' => $activity,
            ])->save();
        }
        Gate::define('timesheet.reports', fn () => true);
        Gate::define('timesheet.export', fn ($actor) => $actor->is($manager));

        $filter = ReportFilters::fromInput(['from' => '2026-01-01', 'to' => '2026-01-03', 'status' => 'approved']);
        $download = app(ReportDownload::class);
        $reports = app(ReportService::class);
        expect(fn () => $download->download($employee, $filter, ExportFormat::Xlsx))->toThrow(AuthorizationException::class)
            ->and($reports->summarize($manager, $filter, ReportGrouping::Project, ReportPeriod::Month)->totalSeconds)->toBe(699);

        $before = glob(storage_path('app/private/timesheet-exports/ts-*')) ?: [];
        $response = $download->download($manager, $filter, ExportFormat::Xlsx);
        expect($response->headers->get('Content-Type'))->toBe(ExportFormat::Xlsx->mimeType())
            ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
        $files = array_values(array_diff(glob(storage_path('app/private/timesheet-exports/ts-*')), $before));
        expect($files)->toHaveCount(1);

        $zip = new ZipArchive;
        expect($zip->open($files[0]))->toBeTrue();
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        expect($sheet)->toContain('<v>699</v>', $note, 't="inlineStr"')
            ->not->toContain('<f>', 'Private outside activity');

        ob_start();
        try {
            $response->sendContent();
            expect(ob_get_contents())->toStartWith('PK');
        } finally {
            ob_end_clean();
        }
        expect(is_file($files[0]))->toBeFalse();

        $response = $download->download($manager, $filter, ExportFormat::Xlsx);
        $project->users()->detach($manager);
        expect($response->sendContent(...))->toThrow(function (StreamedResponseException $exception): void {
            expect($exception->getInnerException())->toBeInstanceOf(AuthorizationException::class);
        });
        expect(glob(storage_path('app/private/timesheet-exports/ts-*')) ?: [])->toBe($before);

        $project->users()->attach($manager);
        config()->set('timesheet.features.export', false);
        expect(fn () => $download->download($manager, $filter, ExportFormat::Xlsx))->toThrow(AuthorizationException::class);
        config()->set('timesheet.features.export', true);
        config()->set('timesheet.export_limits.max_rows', 1);
        $project = $task->project()->firstOrFail();
        $other->project()->firstOrFail()->users()->attach($manager);
        expect(fn () => $download->download($manager, $filter, ExportFormat::Xlsx))->toThrow(ValidationException::class);
    } finally {
        $fixture->down();
    }
})->group('database');

it('downloads a paginated PDF from the same scoped rows and escapes activity text', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $manager = $fixture->employee();
        $employee = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach($manager);

        Gate::define('timesheet.reports', fn ($actor) => $actor->is($manager));
        Gate::define('timesheet.export', fn ($actor) => $actor->is($manager));
        $note = '<img src="https://example.invalid/private.png"> & a literal note';
        for ($i = 0; $i < 35; $i++) {
            (new TimeEntry)->forceFill([
                'user_id' => $employee->getKey(), 'task_id' => $task->getKey(), 'work_date' => '2026-01-03',
                'duration_seconds' => 60, 'entry_type' => EntryType::Manual, 'status' => EntryStatus::Draft,
                'activity_note' => $note,
            ])->save();
        }

        $filters = ReportFilters::fromInput(['from' => '2026-01-03', 'to' => '2026-01-03']);
        $reports = app(ReportService::class);
        $snapshot = $reports->exportSnapshot($manager, $filters);
        expect($snapshot->totalSeconds)->toBe(2100)
            ->and(view('timesheet::exports.report', ['snapshot' => $snapshot])->render())
            ->toContain('00:35:00', '&lt;img')->not->toContain('<img');

        $response = app(ReportDownload::class)->download($manager, $filters, ExportFormat::Pdf);
        expect($response->headers->get('Content-Type'))->toBe('application/pdf');

        ob_start();
        try {
            $response->sendContent();
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        expect($bytes)->toStartWith('%PDF-');
        expect(preg_match_all('/\/Type\s*\/Page\b/', $bytes))->toBeGreaterThan(1);

        config()->set('timesheet.export_limits.pdf_max_rows', 34);
        expect(fn () => app(ReportDownload::class)->download($manager, $filters, ExportFormat::Pdf))->toThrow(ValidationException::class);
    } finally {
        $fixture->down();
    }
})->group('database');
