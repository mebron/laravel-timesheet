<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Commands;

use Illuminate\Console\Command;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Services\ClientServices\CycleGenerator;
use Mebron\Timesheet\Services\ClientServices\StageService;
use Mebron\Timesheet\Support\Services\OrgToday;

final class ServicesDailyCommand extends Command
{
    protected $signature = 'timesheet:services:daily';

    protected $description = 'Create due service cycles and mark overdue stages as delayed';

    public function handle(CycleGenerator $generator, StageService $stages, Clock $clock): int
    {
        $today = OrgToday::from($clock);

        $created = $generator->generate($today);
        $delayed = $stages->markOverdueDelayed($today);

        $this->line("Created {$created} cycle(s); marked {$delayed} stage(s) delayed.");

        return self::SUCCESS;
    }
}
