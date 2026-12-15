<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Schemas;

use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\ServiceQueries;

/** The client service view: a summary header, one tab per cycle and, for managers, the change log. */
final class CycleInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $t = ClientServiceResource::t(...);

        return $schema->columns(1)->components([
            Section::make()->columns(['sm' => 3, 'lg' => 6])->schema([
                TextEntry::make('status')->label($t('status'))->badge()
                    ->formatStateUsing(fn (mixed $state): string => ClientServiceResource::enumLabel($state)),
                TextEntry::make('client.name')->label($t('client')),
                TextEntry::make('frequency')->label($t('frequency'))
                    ->formatStateUsing(fn (mixed $state): string => ClientServiceResource::enumLabel($state)),
                TextEntry::make('assignee_label')->label($t('assignee'))->placeholder($t('none'))
                    ->state(fn (ClientService $record): ?string => ClientServiceResource::userLabel($record->assignee)),
                TextEntry::make('reviewer_label')->label($t('reviewer'))->placeholder($t('none'))
                    ->state(fn (ClientService $record): ?string => ClientServiceResource::userLabel($record->reviewer)),
                TextEntry::make('hours')->label($t('hours'))
                    ->state(fn (ClientService $record): string => round(app(ServiceQueries::class)->hoursLogged($record) / 3600, 2).' h'),
            ]),
            Tabs::make('cycles')->tabs(fn (ClientService $record): array => self::tabs($record)),
        ]);
    }

    /** @return list<Tab> */
    private static function tabs(ClientService $service): array
    {
        $cycles = $service->cycles()
            ->with(['stages' => fn ($query) => $query->orderBy('position'), 'documentRequests', 'notes', 'deliverables'])
            ->reorder('period_start', 'desc')->get();

        $tabs = $cycles->map(fn (ServiceCycle $cycle): Tab => self::cycleTab($cycle))->values()->all();

        if ($tabs === []) {
            $tabs[] = Tab::make(ClientServiceResource::t('period'))->schema([
                TextEntry::make('no_cycles')->hiddenLabel()->state(ClientServiceResource::t('no_cycles')),
            ]);
        }

        $tabs[] = self::changeLogTab($service);

        return array_values($tabs);
    }

    private static function cycleTab(ServiceCycle $cycle): Tab
    {
        $t = ClientServiceResource::t(...);
        $id = (int) $cycle->getKey();
        $date = fn (mixed $value): ?string => $value?->toDateString();
        $publisher = app(DeliverablePublisher::class);

        return Tab::make((string) $cycle->getAttribute('period_label'))->key('cycle-'.$id)
            ->badge(ClientServiceResource::enumLabel($cycle->getAttribute('status')))
            ->schema([
                Grid::make(['sm' => 4])->schema([
                    TextEntry::make("cycle_{$id}_period")->label($t('period'))
                        ->state($date($cycle->getAttribute('period_start')).' – '.$date($cycle->getAttribute('period_end'))),
                    TextEntry::make("cycle_{$id}_due")->label($t('due_date'))->state($date($cycle->getAttribute('due_date'))),
                    TextEntry::make("cycle_{$id}_original_due")->label($t('original_due_date'))
                        ->state($date($cycle->getAttribute('original_due_date'))),
                    TextEntry::make("cycle_{$id}_status")->label($t('status'))->badge()
                        ->state(ClientServiceResource::enumLabel($cycle->getAttribute('status'))),
                ]),
                self::list("cycle_{$id}_stages", $t('stages'), $cycle->stages->map(fn (CycleStage $stage): array => [
                    'name' => (string) $stage->getAttribute('name').($stage->getAttribute('is_filing') ? ' ★' : ''),
                    'planned' => $date($stage->getAttribute('planned_date')),
                    'original' => $date($stage->getAttribute('original_planned_date')),
                    'actual' => $date($stage->getAttribute('actual_date')),
                    'status' => ClientServiceResource::enumLabel($stage->getAttribute('status')),
                    'delay' => $stage->getAttribute('delay_reason') === null ? null
                        : trim(ClientServiceResource::enumLabel($stage->getAttribute('delay_reason')).' '.$stage->getAttribute('delay_explanation')),
                ])->all(), [
                    'name' => $t('stage_name'), 'planned' => $t('planned_date'), 'original' => $t('original_planned_date'),
                    'actual' => $t('actual_date'), 'status' => $t('status'), 'delay' => $t('delay'),
                ]),
                self::list("cycle_{$id}_documents", $t('document_requests'), $cycle->documentRequests->map(fn (DocumentRequest $request): array => [
                    'label' => (string) $request->getAttribute('label'),
                    'status' => ClientServiceResource::enumLabel($request->getAttribute('status')),
                    'received' => $request->getAttribute('received_at')?->toDateString(),
                ])->all(), ['label' => $t('document'), 'status' => $t('status'), 'received' => $t('when')]),
                self::list("cycle_{$id}_notes", $t('notes'), $cycle->notes->sortByDesc('id')->map(fn (CycleNote $note): array => [
                    'body' => (string) $note->getAttribute('body'),
                    'by' => ClientServiceResource::userLabel($note->author),
                    'when' => $note->getAttribute('created_at')?->toDateTimeString(),
                    'shared' => $note->getAttribute('share_with_client') ? '✓' : null,
                ])->values()->all(), ['body' => $t('note'), 'by' => $t('by'), 'when' => $t('when'), 'shared' => $t('shared')]),
                self::list("cycle_{$id}_files", $t('files'), $cycle->deliverables->map(fn (CycleDeliverable $file): array => [
                    'label' => (string) $file->getAttribute('label'),
                    'kind' => ClientServiceResource::enumLabel($file->getAttribute('kind')),
                    'when' => $file->getAttribute('created_at')?->toDateTimeString(),
                    'url' => $publisher->url((string) $file->getAttribute('host_reference')),
                ])->all(), ['label' => $t('file'), 'kind' => $t('kind'), 'when' => $t('when'), 'url' => $t('open')]),
            ]);
    }

    private static function changeLogTab(ClientService $service): Tab
    {
        $t = ClientServiceResource::t(...);

        return Tab::make($t('change_log'))->key('change-log')
            ->visible(fn (): bool => ClientServiceResource::canManage())
            ->schema(fn (): array => [
                self::list('change_log_events', $t('change_log'), app(ServiceQueries::class)
                    ->changeLog(ClientServiceResource::actor(), $service)->sortByDesc('id')
                    ->map(fn (AuditEvent $event): array => [
                        'when' => $event->getAttribute('created_at')?->toDateTimeString(),
                        'event' => $event->getAttribute('subject_type').': '.ClientServiceResource::enumLabel($event->getAttribute('event')),
                        'by' => ClientServiceResource::userLabel($event->actor),
                        'reason' => $event->getAttribute('reason'),
                    ])->values()->all(), ['when' => $t('when'), 'event' => $t('event'), 'by' => $t('by'), 'reason' => $t('reason')]),
            ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $columns  item key => label
     */
    private static function list(string $name, string $label, array $rows, array $columns): RepeatableEntry
    {
        $entries = [];
        foreach ($columns as $key => $columnLabel) {
            $entry = TextEntry::make($key)->label($columnLabel)->placeholder('—');
            $entries[] = $key === 'url'
                ? $entry->formatStateUsing(fn (): string => $columnLabel)->url(fn (?string $state): ?string => $state)->openUrlInNewTab()
                : $entry;
        }

        return RepeatableEntry::make($name)->label($label)->state($rows)->placeholder(ClientServiceResource::t('none'))
            ->schema($entries)->columns(['sm' => count($columns)]);
    }
}
