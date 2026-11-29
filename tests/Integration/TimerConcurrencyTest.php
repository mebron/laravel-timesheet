<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Models\TimerSession;
use Mebron\Timesheet\Services\TimerService;
use Mebron\Timesheet\Tests\Fixtures\Models\HostEmployee;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;
use Symfony\Component\Process\Process;

it('serializes concurrent starts and finalization across independent MySQL connections', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $actor = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach($actor);
        $task->users()->attach($actor);

        $race = function (string $action, string $argument) use ($actor): array {
            $workers = [];
            DB::beginTransaction();
            try {
                HostEmployee::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
                for ($index = 0; $index < 2; $index++) {
                    $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/timer-worker.php', $action, (string) $actor->getKey(), $argument]);
                    $worker->setTimeout(20)->start();
                    $workers[] = $worker;
                }

                foreach ($workers as $worker) {
                    expect($worker->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'ready')))->toBeTrue($worker->getOutput().$worker->getErrorOutput())
                        ->and($worker->isRunning())->toBeTrue($worker->getOutput().$worker->getErrorOutput());
                }
            } finally {
                DB::rollBack();
            }

            try {
                $results = [];
                foreach ($workers as $worker) {
                    expect($worker->wait())->toBe(0, $worker->getErrorOutput());
                    $lines = preg_split('/\R/', trim($worker->getOutput()));
                    $results[] = end($lines);
                }

                return $results;
            } finally {
                foreach ($workers as $worker) {
                    $worker->stop(0);
                }
            }
        };

        $results = $race('start', (string) $task->getKey());
        sort($results);
        expect($results)->toBe(['conflict', 'started'])
            ->and(TimerSession::query()->count())->toBe(1);

        Gate::define('timesheet.record', fn () => true);
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-01-01 08:05:00', 'UTC')));
        $stopped = app(TimerService::class)->stop($actor);
        $results = $race('finalize', $stopped->getAttribute('operation_id'));
        $entry = TimeEntry::query()->sole();
        expect($results)->toBe(['entry='.$entry->getKey(), 'entry='.$entry->getKey()])
            ->and($entry->getAttribute('duration_seconds'))->toBe(300)
            ->and(TimerSession::query()->count())->toBe(0);
    } finally {
        $fixture->down();
    }
})->group('database', 'concurrency')->skip(getenv('TIMESHEET_TEST_DB') !== 'mysql', 'Requires independent MySQL connections and row locks.');
