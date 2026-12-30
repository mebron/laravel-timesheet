<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Data\Services\ServiceReportFilters;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Enums\Services\ServiceReport;
use Mebron\Timesheet\Events\TimeEntryApproved;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientDocument;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ApprovalService;
use Mebron\Timesheet\Services\ClientServices\ServiceReportService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

function queriesFor(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $work();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

it('approves any number of entries with the same number of queries', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-07-20 09:00:00', 'UTC')));
        $staff = $fixture->employee();
        $manager = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach([$staff->getKey(), $manager->getKey()]);
        // Not a full manager, so project membership is checked too.
        Gate::define('timesheet.approve', fn ($actor) => $actor->is($manager));
        $make = fn (int $count): array => array_map(function () use ($staff, $task): int {
            $entry = new TimeEntry;
            $entry->forceFill([
                'user_id' => $staff->getKey(), 'task_id' => $task->getKey(), 'work_date' => '2026-07-19', 'duration_seconds' => 60,
                'activity_note' => 'Synthetic', 'entry_type' => EntryType::Manual, 'status' => EntryStatus::Submitted,
            ])->save();

            return (int) $entry->getKey();
        }, range(1, $count));
        [$few, $many] = [$make(2), $make(40)];
        $approved = [];
        Event::listen(TimeEntryApproved::class, function (TimeEntryApproved $event) use (&$approved): void {
            $approved[] = $event->entryId;
        });
        $service = app(ApprovalService::class);

        $baseline = queriesFor(fn () => $service->approve($manager, $few));
        $result = null;
        expect(queriesFor(function () use ($service, $manager, $many, &$result): void {
            $result = $service->approve($manager, $many);
        }))->toBe($baseline);

        $stored = TimeEntry::query()->whereKey($many)->get();
        $audit = AuditEvent::query()->where('event', 'approved')->where('subject_type', 'TimeEntry')->get();
        expect($approved)->toBe([...$few, ...$many])
            ->and($stored->every(fn (TimeEntry $entry): bool => $entry->getAttribute('status') === EntryStatus::Approved
                && (int) $entry->getAttribute('approved_by') === $manager->getKey()
                && $entry->getAttribute('approved_at')->toDateTimeString() === '2026-07-20 09:00:00'))->toBeTrue()
            ->and($result->first()->isDirty())->toBeFalse()
            ->and($result->first()->getAttribute('status'))->toBe(EntryStatus::Approved)
            ->and($audit)->toHaveCount(42)
            ->and($audit->last()->getAttribute('metadata'))->toBe([])
            ->and($audit->last()->getAttribute('created_at'))->toBeInstanceOf(CarbonImmutable::class);
    } finally {
        $fixture->down();
    }
})->group('database');

it('loads documents for any number of clients with the same number of queries', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $today = CarbonImmutable::parse('2026-07-20', 'UTC');
        app()->instance(Clock::class, new TestClock($today->setTime(9, 0)));
        $reporter = $fixture->employee();
        $staff = $fixture->employee();
        Gate::define('timesheet.services.reports', fn ($actor) => $actor->is($reporter));
        $make = function (int $count) use ($staff): void {
            foreach (range(1, $count) as $ignored) {
                $client = Client::factory()->create();
                ClientService::factory()->create(['client_id' => $client->getKey(), 'assigned_user_id' => $staff->getKey()]);
                (new ClientDocument)->forceFill([
                    'client_id' => $client->getKey(), 'type' => 'pan', 'label' => 'PAN', 'path' => 'x', 'disk' => 'local',
                    'expires_on' => '2026-08-01', 'uploaded_by' => $staff->getKey(),
                ])->save();
            }
        };
        $service = app(ServiceReportService::class);
        $dashboard = fn (): array => $service->dashboard($reporter, $today);
        $expiry = fn (): array => $service->rows($reporter, ServiceReport::DocumentExpiry, ServiceReportFilters::none());

        $make(2);
        $before = [queriesFor($dashboard), queriesFor($expiry)];
        $make(10);

        expect([queriesFor($dashboard), queriesFor($expiry)])->toBe($before)
            ->and($dashboard()['docs_expiring_30'])->toBe(12)
            ->and($expiry()['rows'])->toHaveCount(12);
    } finally {
        $fixture->down();
    }
});
