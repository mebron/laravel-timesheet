<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages\Services;

use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Filament\Pages\AuthorizedPage;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;
use Mebron\Timesheet\Models\Services\ReminderSnooze;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Notifications\Services\ServiceReminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;
use Mebron\Timesheet\Services\ClientServices\Reminders\SnoozeService;
use Mebron\Timesheet\Services\ClientServices\ServiceQueries;
use Mebron\Timesheet\Support\Services\OrgToday;

/** The staff member's open cycles by due date, plus their snoozable reminders. */
final class MyWorkPage extends AuthorizedPage
{
    protected static ?string $slug = 'timesheet/my-work';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected string $view = 'timesheet::filament.services.my-work';

    protected static function capability(): Capability
    {
        return Capability::ServicesWork;
    }

    /** @return list<Capability> */
    protected static function capabilities(): array
    {
        return [Capability::ServicesWork, Capability::ServicesManage];
    }

    public static function getNavigationGroup(): string
    {
        return (string) __('timesheet::services.nav_group');
    }

    public static function getNavigationLabel(): string
    {
        return ClientServiceResource::t('my_work', 'work');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    /**
     * Snooze choices offered, capped by the configured maximum.
     *
     * @return list<int>
     */
    public function snoozeOptions(): array
    {
        $max = config('timesheet.services.snooze_max_days', 2);

        return array_values(array_filter([1, 2], fn (int $days): bool => $days <= (is_int($max) ? $max : 2)));
    }

    public function snooze(string $notificationId, int $days): void
    {
        $actor = $this->actor();
        abort_unless(in_array($days, $this->snoozeOptions(), true), 422);

        try {
            app(SnoozeService::class)->snooze($actor, $notificationId, app(Clock::class)->now()->addDays($days));
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

            return;
        }

        Notification::make()->success()->title(ClientServiceResource::t('saved'))->send();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $actor = $this->actor();
        $today = OrgToday::from(app(Clock::class));

        $rows = app(ServiceQueries::class)->myWork($actor)->map(function (ServiceCycle $cycle) use ($today): array {
            $next = $cycle->stages->first(fn ($stage): bool => $stage->getAttribute('status') !== StageStatus::Done);

            return [
                'id' => (int) $cycle->getKey(),
                'url' => CycleWorkspacePage::getUrl(['cycle' => $cycle->getKey()]),
                'client' => (string) $cycle->service?->client?->getAttribute('name'),
                'service' => (string) $cycle->service?->getAttribute('name'),
                'period' => (string) $cycle->getAttribute('period_label'),
                'due' => $cycle->getAttribute('due_date')?->toDateString(),
                'next' => $next === null ? null : (string) $next->getAttribute('name'),
                'flagged' => $cycle->isFlagged($today),
            ];
        })->all();

        return ['rows' => $rows, 'reminders' => $this->reminders($actor)];
    }

    /** @return list<array{id: string, title: string, body: string, url: ?string, snoozed_until: ?string}> */
    private function reminders(Authenticatable $actor): array
    {
        if (! $actor instanceof Model) {
            return [];
        }

        $now = app(Clock::class)->now()->utc();
        $snoozes = ReminderSnooze::query()->where('user_id', $actor->getAuthIdentifier())
            ->where('snoozed_until', '>', $now->toDateTimeString())->pluck('snoozed_until', 'notifiable_key');

        /** @var Collection<int, DatabaseNotification> $notifications */
        $notifications = DatabaseNotification::query()
            ->where('notifiable_type', $actor->getMorphClass())->where('notifiable_id', $actor->getKey())
            ->whereNull('read_at')->latest()->limit(100)->get();

        $items = [];

        foreach ($notifications as $notification) {
            $data = $notification->getAttribute('data');
            $type = is_array($data) && ($data['module'] ?? null) === ServiceReminder::MODULE && is_string($data['type'] ?? null)
                ? ReminderType::tryFrom($data['type']) : null;

            if ($type === null || ! $type->isSnoozable() || ! is_string($data['subject_type'] ?? null) || ! is_int($data['subject_id'] ?? null)) {
                continue;
            }

            $until = $snoozes[Reminder::key($type, $data['subject_type'], $data['subject_id'])] ?? null;

            $items[] = [
                'id' => (string) $notification->getKey(),
                'title' => (string) ($data['title'] ?? ''),
                'body' => (string) ($data['body'] ?? ''),
                'url' => is_string($data['url'] ?? null) ? $data['url'] : null,
                'snoozed_until' => $until === null ? null : CarbonImmutable::parse((string) $until, 'UTC')->toDateString(),
            ];
        }

        return $items;
    }
}
