<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderDispatcher;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\Triggers\ClientApprovalPending;
use Mebron\Timesheet\Services\ClientServices\Reminders\Triggers\ClientDeadlineUpcoming;
use Mebron\Timesheet\Services\ClientServices\Reminders\Triggers\ClientDocumentExpiring;
use Mebron\Timesheet\Services\ClientServices\Reminders\Triggers\ClientDocumentsRequested;
use Mebron\Timesheet\Services\ClientServices\Reminders\Triggers\ClientInfoPending;
use Mebron\Timesheet\Services\ClientServices\Reminders\Triggers\DueApproaching;
use Mebron\Timesheet\Services\ClientServices\Reminders\Triggers\DueMissed;
use Mebron\Timesheet\Services\ClientServices\Reminders\Triggers\StageStale;
use Mebron\Timesheet\Support\Services\OrgToday;
use Throwable;

final class ServicesRemindCommand extends Command
{
    /** @var list<class-string<ReminderTrigger>> */
    public const array TRIGGERS = [
        DueApproaching::class,
        DueMissed::class,
        StageStale::class,
        ClientInfoPending::class,
        ClientDocumentsRequested::class,
        ClientDeadlineUpcoming::class,
        ClientApprovalPending::class,
        ClientDocumentExpiring::class,
    ];

    protected $signature = 'timesheet:services:remind';

    protected $description = 'Send the daily client service reminders (safe to run more than once a day)';

    public function handle(Container $container, ReminderDispatcher $dispatcher, Clock $clock): int
    {
        $today = OrgToday::from($clock);
        $sent = 0;

        foreach (self::TRIGGERS as $class) {
            // One failing trigger (e.g. a host adapter error) must not stop the others; it is reported.
            try {
                foreach ($container->make($class)->collect($today) as $reminder) {
                    $sent += $dispatcher->send($reminder, $today);
                }
            } catch (Throwable $e) {
                report($e);
                $this->warn(class_basename($class).' failed: '.$e->getMessage());
            }
        }

        $this->line("Sent {$sent} reminder(s).");

        return self::SUCCESS;
    }
}
