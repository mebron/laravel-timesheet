<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Exports;

use Mebron\Timesheet\Data\ExportSnapshot;
use Mebron\Timesheet\Enums\EntryStatus;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

final class XlsxReportWriter
{
    public function write(string $path, string $tempDirectory, ExportSnapshot $snapshot): void
    {
        $options = new Options;
        $options->setTempFolder($tempDirectory);
        $writer = new Writer($options);
        $writer->openToFile($path);

        try {
            $writer->addRow($this->row([(string) __('timesheet::reports.title'), $snapshot->filters->from, $snapshot->filters->to]));
            $writer->addRow($this->row([(string) __('timesheet::reports.total'), $snapshot->totalSeconds]));
            $writer->addRow($this->row([(string) __('timesheet::reports.internal'), $snapshot->internalSeconds]));
            $writer->addRow($this->row([(string) __('timesheet::reports.external'), $snapshot->externalSeconds()]));
            $writer->addRow($this->row([(string) __('timesheet::reports.distinct_staff'), $snapshot->distinctStaff]));
            $writer->addRow($this->row(array_map(static fn (string $key): string => (string) __('timesheet::ui.'.$key), [
                'work_date', 'client', 'project', 'task', 'employee', 'seconds', 'status', 'activity',
            ])));

            foreach ($snapshot->entries as $entry) {
                $status = $entry->getAttribute('status');
                $employee = $entry->user?->getAttributes()['name'] ?? '#'.$entry->getAttribute('user_id');

                $writer->addRow($this->row([
                    (string) $entry->getAttribute('work_date'),
                    (string) $entry->task?->project?->client?->getAttribute('name'),
                    (string) $entry->task?->project?->getAttribute('name'),
                    (string) $entry->task?->getAttribute('name'),
                    (string) $employee,
                    (int) $entry->getAttribute('duration_seconds'),
                    $status instanceof EntryStatus ? (string) __('timesheet::ui.status_'.$status->value) : '',
                    (string) $entry->getAttribute('activity_note'),
                ]));
            }
        } finally {
            $writer->close();
        }
    }

    /** @param list<string|int> $values */
    private function row(array $values): Row
    {
        return new Row(array_map(
            static fn (string|int $value): Cell => is_string($value) ? new StringCell($value, null) : Cell::fromValue($value),
            $values,
        ));
    }
}
