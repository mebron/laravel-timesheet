<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DelayReason;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\StageService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

function withStageFixture(Closure $test, string $now = '2026-07-15 09:00:00', ?string $timezone = null): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        if ($timezone !== null) {
            config(['timesheet.timezone' => $timezone]);
        }
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse($now, 'UTC')));
        $manager = $fixture->employee();
        $staff = $fixture->employee();
        $reviewer = $fixture->employee();
        $stranger = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));
        Gate::define('timesheet.services.work', fn ($actor) => $actor->is($staff) || $actor->is($reviewer) || $actor->is($stranger));
        $service = ClientService::factory()->create([
            'assigned_user_id' => $staff->getKey(),
            'reviewer_user_id' => $reviewer->getKey(),
        ]);
        $cycle = ServiceCycle::factory()->create([
            'client_service_id' => $service->getKey(),
            'due_date' => '2026-07-28',
            'original_due_date' => '2026-07-28',
        ]);
        $stages = [];
        foreach ([['Preparation', '2026-07-10', false], ['Review', '2026-07-20', false], ['Filed', '2026-07-26', true]] as $i => [$name, $planned, $filing]) {
            $stages[$name] = CycleStage::factory()->create([
                'cycle_id' => $cycle->getKey(), 'name' => $name, 'position' => $i, 'is_filing' => $filing,
                'planned_date' => $planned, 'original_planned_date' => $planned,
            ]);
        }
        $test($manager, $staff, $reviewer, $stranger, $cycle, $stages);
    } finally {
        $fixture->down();
    }
}

function stageDay(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date, 'UTC')->startOfDay();
}

it('marks an on-time actual date done and logs history', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $stage = app(StageService::class)->update($staff, (int) $stages['Review']->getKey(), StageStatus::Done, stageDay('2026-07-14'), null, null);

        expect($stage->getAttribute('status'))->toBe(StageStatus::Done)
            ->and($stage->getAttribute('actual_date')->toDateString())->toBe('2026-07-14')
            ->and($stage->dateChanges()->where('field', 'actual_date')->sole()->getAttribute('new_value'))->toBe('2026-07-14')
            ->and(AuditEvent::query()->where('subject_type', 'CycleStage')->where('subject_id', $stage->getKey())->exists())->toBeTrue();
    });
});

it('rejects a future actual date', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        expect(fn () => app(StageService::class)->update($staff, (int) $stages['Preparation']->getKey(), StageStatus::Done, stageDay('2026-07-16'), null, null))
            ->toThrow(ValidationException::class);
    });
});

it('accepts tomorrow in UTC when it is already today in the organisation timezone', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $stage = app(StageService::class)->update($staff, (int) $stages['Preparation']->getKey(), StageStatus::Done, stageDay('2026-12-16'), DelayReason::Other, 'Entered after midnight locally');

        expect($stage->getAttribute('actual_date')->toDateString())->toBe('2026-12-16');
    }, '2026-12-15 20:30:00', 'Asia/Dubai');
});

it('rejects an actual date earlier than the previous stage actual date', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);
        $service->update($staff, (int) $stages['Preparation']->getKey(), StageStatus::Done, stageDay('2026-07-09'), null, null);

        try {
            $service->update($staff, (int) $stages['Review']->getKey(), StageStatus::Done, stageDay('2026-07-08'), null, null);
            $this->fail('expected validation exception');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('actual_date');
        }
    });
});

it('requires a reason and explanation for a late actual date', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);
        $id = (int) $stages['Preparation']->getKey();

        try {
            $service->update($staff, $id, StageStatus::Done, stageDay('2026-07-12'), null, null);
            $this->fail('expected validation exception');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('delay_reason');
        }

        try {
            $service->update($staff, $id, StageStatus::Done, stageDay('2026-07-12'), DelayReason::ClientDelay, 'short');
            $this->fail('expected validation exception');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('delay_explanation');
        }

        $stage = $service->update($staff, $id, StageStatus::Done, stageDay('2026-07-12'), DelayReason::ClientDelay, 'Client sent documents late');

        expect($stage->getAttribute('status'))->toBe(StageStatus::Done)
            ->and($stage->getAttribute('delay_reason'))->toBe(DelayReason::ClientDelay)
            ->and($stage->getAttribute('delay_explanation'))->toBe('Client sent documents late')
            ->and($stage->dateChanges()->sole()->getAttribute('delay_reason'))->toBe(DelayReason::ClientDelay);
    });
});

it('stores a late non-done update as delayed', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $stage = app(StageService::class)->update($staff, (int) $stages['Preparation']->getKey(), StageStatus::InProgress, null, DelayReason::Workload, 'Team is stretched this week');

        expect($stage->getAttribute('status'))->toBe(StageStatus::Delayed)
            ->and($stage->getAttribute('delay_reason'))->toBe(DelayReason::Workload);
    });
});

it('rejects a stage update on a cycle that is not open', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $cycle->forceFill(['status' => CycleStatus::Closed])->save();

        expect(fn () => app(StageService::class)->update($staff, (int) $stages['Review']->getKey(), StageStatus::InProgress, null, null, null))
            ->toThrow(DomainException::class, 'cycle_not_open');
    });
});

it('lets the assignee and reviewer work but not an unassigned user', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);
        $id = (int) $stages['Review']->getKey();

        $service->update($reviewer, $id, StageStatus::InProgress, null, null, null);
        $service->update($manager, $id, StageStatus::InProgress, null, null, null);

        expect(fn () => $service->update($stranger, $id, StageStatus::InProgress, null, null, null))
            ->toThrow(AuthorizationException::class);
    });
});

it('changes a planned date only with a reason and keeps the original', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);
        $id = (int) $stages['Review']->getKey();

        expect(fn () => $service->changePlannedDate($staff, $id, stageDay('2026-07-22'), 'Client asked for more time'))
            ->toThrow(AuthorizationException::class);

        try {
            $service->changePlannedDate($manager, $id, stageDay('2026-07-22'), '  ');
            $this->fail('expected validation exception');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('reason');
        }

        $service->changePlannedDate($manager, $id, stageDay('2026-07-22'), 'Client asked for more time');
        $stage = $stages['Review']->refresh();
        $change = $stage->dateChanges()->sole();

        expect($stage->getAttribute('planned_date')->toDateString())->toBe('2026-07-22')
            ->and($stage->getAttribute('original_planned_date')->toDateString())->toBe('2026-07-20')
            ->and($change->getAttribute('field'))->toBe('planned_date')
            ->and($change->getAttribute('old_value'))->toBe('2026-07-20')
            ->and($change->getAttribute('new_value'))->toBe('2026-07-22')
            ->and($change->getAttribute('reason'))->toBe('Client asked for more time');
    });
});

it('changes the cycle due date with a reason, keeping the original and recording history', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);

        expect(fn () => $service->changeDueDate($staff, (int) $cycle->getKey(), stageDay('2026-08-05'), 'Extension granted'))
            ->toThrow(AuthorizationException::class);
        expect(fn () => $service->changeDueDate($manager, (int) $cycle->getKey(), stageDay('2026-08-05'), ''))
            ->toThrow(ValidationException::class);

        $service->changeDueDate($manager, (int) $cycle->getKey(), stageDay('2026-08-05'), 'Extension granted');
        $cycle->refresh();
        $change = $stages['Filed']->dateChanges()->sole();

        expect($cycle->getAttribute('due_date')->toDateString())->toBe('2026-08-05')
            ->and($cycle->getAttribute('original_due_date')->toDateString())->toBe('2026-07-28')
            ->and($change->getAttribute('field'))->toBe('due_date')
            ->and($change->getAttribute('old_value'))->toBe('2026-07-28')
            ->and($change->getAttribute('new_value'))->toBe('2026-08-05');
    });
});

it('adds a stage after a position and renumbers', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        expect(fn () => app(StageService::class)->addStage($staff, (int) $cycle->getKey(), 'X', null, 0))
            ->toThrow(AuthorizationException::class);

        $new = app(StageService::class)->addStage($manager, (int) $cycle->getKey(), 'Quality check', stageDay('2026-07-22'), 1);

        expect($new->getAttribute('position'))->toBe(2)
            ->and($new->getAttribute('original_planned_date')->toDateString())->toBe('2026-07-22')
            ->and($cycle->stages()->pluck('name')->all())->toBe(['Preparation', 'Review', 'Quality check', 'Filed'])
            ->and($cycle->stages()->pluck('position')->all())->toBe([0, 1, 2, 3]);

        expect(fn () => app(StageService::class)->addStage($stranger, (int) $cycle->getKey(), 'X', null, 0))
            ->toThrow(AuthorizationException::class);
    });
});

it('marks overdue unfinished stages delayed and returns the count', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        // Preparation (07-10) overdue; Review (07-20) and Filed (07-26) not yet; add a done overdue stage.
        CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'position' => 9, 'planned_date' => '2026-07-01', 'status' => StageStatus::Done, 'actual_date' => '2026-07-01']);

        $count = app(StageService::class)->markOverdueDelayed(stageDay('2026-07-15'));

        expect($count)->toBe(1)
            ->and($stages['Preparation']->refresh()->getAttribute('status'))->toBe(StageStatus::Delayed)
            ->and($stages['Review']->refresh()->getAttribute('status'))->toBe(StageStatus::Pending)
            ->and(app(StageService::class)->markOverdueDelayed(stageDay('2026-07-15')))->toBe(0);
    });
});

it('rejects an actual date later than a following stage and clearing one a following stage depends on', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);
        $service->update($staff, (int) $stages['Preparation']->getKey(), StageStatus::Done, stageDay('2026-07-09'), null, null);
        $service->update($staff, (int) $stages['Review']->getKey(), StageStatus::Done, stageDay('2026-07-10'), null, null);

        try {
            $service->update($staff, (int) $stages['Preparation']->getKey(), StageStatus::Done, stageDay('2026-07-11'), DelayReason::Other, 'Re-dated after review');
            $this->fail('expected validation exception');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('actual_date');
        }

        expect(fn () => $service->update($staff, (int) $stages['Preparation']->getKey(), StageStatus::InProgress, null, DelayReason::Other, 'Clearing the date again'))
            ->toThrow(ValidationException::class);
    });
});

it('does not treat a stage completed on its planned day as delayed under a non-UTC app timezone', function (): void {
    $original = date_default_timezone_get();
    config(['app.timezone' => 'Asia/Dubai']);
    date_default_timezone_set('Asia/Dubai');

    try {
        withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
            $stage = app(StageService::class)->update($staff, (int) $stages['Preparation']->getKey(), StageStatus::Done, stageDay('2026-07-10'), null, null);

            expect($stage->getAttribute('status'))->toBe(StageStatus::Done)
                ->and($stage->getAttribute('delay_reason'))->toBeNull();
        });
    } finally {
        date_default_timezone_set($original);
    }
});

it('keeps a delay in history when a late update has a reason but no actual date, even after it is cleared', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);
        $id = (int) $stages['Preparation']->getKey();
        $service->update($staff, $id, StageStatus::InProgress, null, DelayReason::Workload, 'Team is stretched this week');
        $service->update($staff, $id, StageStatus::Done, stageDay('2026-07-14'), DelayReason::ClientDelay, 'Client documents arrived late');

        $changes = $stages['Preparation']->dateChanges()->get();
        $delay = $changes->firstWhere('field', 'delay');

        expect($delay->getAttribute('delay_reason'))->toBe(DelayReason::Workload)
            ->and($delay->getAttribute('reason'))->toBe('Team is stretched this week')
            ->and($changes->firstWhere('field', 'actual_date')->getAttribute('delay_reason'))->toBe(DelayReason::ClientDelay);
    });
});

it('clears the delayed status when the planned date moves ahead', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);
        $untouched = $stages['Preparation'];
        $service->markOverdueDelayed(stageDay('2026-07-15'));
        $service->changePlannedDate($manager, (int) $untouched->getKey(), stageDay('2026-07-14'), 'Still in the past');
        expect($untouched->refresh()->getAttribute('status'))->toBe(StageStatus::Delayed);

        $service->changePlannedDate($manager, (int) $untouched->getKey(), stageDay('2026-07-18'), 'Agreed with the client');
        expect($untouched->refresh()->getAttribute('status'))->toBe(StageStatus::Pending)
            ->and($cycle->refresh()->isFlagged(stageDay('2026-07-15')))->toBeFalse();

        $service->update($staff, (int) $untouched->getKey(), StageStatus::InProgress, null, null, null);
        $service->markOverdueDelayed(stageDay('2026-07-19'));
        $service->changePlannedDate($manager, (int) $untouched->getKey(), stageDay('2026-07-25'), 'Agreed again');
        expect($untouched->refresh()->getAttribute('status'))->toBe(StageStatus::InProgress);
    });
});

it('drops a superseded delay reason but keeps it in the history', function (): void {
    withStageFixture(function ($manager, $staff, $reviewer, $stranger, $cycle, $stages): void {
        $service = app(StageService::class);
        $id = (int) $stages['Preparation']->getKey();
        $service->update($staff, $id, StageStatus::InProgress, null, DelayReason::Workload, 'Too much work this week');
        $service->changePlannedDate($manager, $id, stageDay('2026-07-18'), 'Agreed with the client');

        $stage = $stages['Preparation']->refresh();
        expect($stage->getAttribute('status'))->toBe(StageStatus::InProgress)
            ->and($stage->getAttribute('delay_reason'))->toBeNull()
            ->and($stage->getAttribute('delay_explanation'))->toBeNull()
            ->and($stage->dateChanges()->where('field', 'delay')->exists())->toBeTrue();
    });
});
