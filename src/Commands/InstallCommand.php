<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Commands;

use Illuminate\Console\Command;

final class InstallCommand extends Command
{
    protected $signature = 'timesheet:install';

    public function __construct()
    {
        parent::__construct();
        $this->setDescription((string) __('timesheet::install.description'));
    }

    public function handle(): int
    {
        $result = $this->call('vendor:publish', ['--tag' => 'timesheet-config']);

        if ($result !== self::SUCCESS) {
            return $result;
        }

        $this->components->info((string) __('timesheet::install.next'));
        $this->components->bulletList([
            (string) __('timesheet::install.identity'),
            (string) __('timesheet::install.migrate'),
            (string) __('timesheet::install.panel'),
        ]);

        return self::SUCCESS;
    }
}
