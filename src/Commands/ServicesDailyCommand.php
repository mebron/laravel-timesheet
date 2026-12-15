<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Commands;

use Illuminate\Console\Command;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Services\ClientServices\CycleGenerator;
use Mebron\Timesheet\Services\ClientServices\StageService;
use Mebron\Timesheet\Support\Services\OrgToday;
use Throwable;

final class ServicesDailyCommand extends Command
{
    protected $signature = 'timesheet:services:daily';

    protected $description = 'Create due service cycles and mark overdue stages as delayed';

    public function handle(CycleGenerator $generator, StageService $stages, Clock $clock): int
    {
        $today = OrgToday::from($clock);
        $failed = false;

        // A failing service is reported and skipped so the others, and the overdue marking, still run.
        $created = $generator->generate($today, function (ClientService $service, Throwable $e) use (&$failed): void {
            $failed = true;
            $this->error("Service #{$service->getKey()} failed: {$e->getMessage()}");
        });

        try {
            $delayed = $stages->markOverdueDelayed($today);
        } catch (Throwable $e) {
            report($e);
            $this->error("Marking overdue stages failed: {$e->getMessage()}");
            $failed = true;
            $delayed = 0;
        }

        $this->line("Created {$created} cycle(s); marked {$delayed} stage(s) delayed.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
