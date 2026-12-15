<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Data\Services\OnboardingData;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\FieldType;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Events\Services\ServiceAssigned;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Models\Services\TemplateField;
use Mebron\Timesheet\Services\AuditLog;
use Mebron\Timesheet\Services\MasterDataService;
use Mebron\Timesheet\Services\RoleSettingsService;
use Mebron\Timesheet\Services\WriteRateLimiter;
use Mebron\Timesheet\Support\Services\Period;
use Mebron\Timesheet\Support\Services\PeriodCalculator;

final readonly class OnboardingService
{
    private const int MAX_PROJECT_NAME = 255;

    private const string PROJECT_NAME_SEPARATOR = ' – ';

    public function __construct(
        private ServiceAccess $access,
        private ClientDirectory $directory,
        private RoleSettingsService $roleSettings,
        private MasterDataService $masterData,
        private CycleFactory $cycles,
        private PeriodCalculator $periods,
        private AuditLog $audit,
        private WriteRateLimiter $rateLimiter,
    ) {}

    /**
     * The first cycle as onboarding would create it. Writes nothing.
     *
     * @return array{period: Period, due_date: ?CarbonImmutable, stages: list<array{name: string, position: int, is_filing: bool, awaits_client: ?string, planned_date: ?CarbonImmutable}>}
     */
    public function preview(OnboardingData $data): array
    {
        $period = $this->periods->periodContaining($data->frequency, $data->startDate);
        $due = $this->cycles->dueDate($data->dueRule, $period, $data->startDate, $data->fyEndMonth, $data->dueDateOverride);

        return [
            'period' => $period,
            'due_date' => $due,
            'stages' => $this->cycles->planStages($data->stages, $due),
        ];
    }

    public function create(Authenticatable $actor, OnboardingData $data): ClientService
    {
        $this->access->authorizeManage($actor);
        $this->rateLimiter->consume($actor);

        return DB::transaction(function () use ($actor, $data): ClientService {
            $client = $this->resolveClient($actor, $data);
            $template = $data->templateId === null ? null
                : ServiceTemplate::query()->with('fields')->whereNull('archived_at')->findOrFail($data->templateId);

            $this->validateStaff($data);
            $this->validateFieldValues($template, $data->fieldValues);

            $period = $this->periods->periodContaining($data->frequency, $data->startDate);
            $due = $this->cycles->dueDate($data->dueRule, $period, $data->startDate, $data->fyEndMonth, $data->dueDateOverride)
                ?? throw ValidationException::withMessages(['due_date' => 'A due date is required when no due-date rule applies.']);
            $this->rejectDuplicate($client, $data, $period);

            $members = array_values(array_unique(array_filter([$data->assignedUserId, $data->reviewerUserId], fn (?int $id): bool => $id !== null)));
            $project = $this->masterData->createServiceProject(
                $actor,
                $client,
                $this->projectName($data->name, (string) $client->getAttribute('name')),
                'SVC-TMP-'.strtoupper(Str::random(16)),
                $members,
            );

            $service = new ClientService;
            $service->forceFill([
                'client_id' => $client->getKey(),
                'template_id' => $template?->getKey(),
                'project_id' => $project->getKey(),
                'name' => $data->name,
                'start_date' => $data->startDate->toDateString(),
                'end_date' => $data->endDate?->toDateString(),
                'frequency' => $data->frequency,
                'assigned_user_id' => $data->assignedUserId,
                'reviewer_user_id' => $data->reviewerUserId,
                'referral_partner' => $data->referralPartner,
                'remarks' => $data->remarks,
                'field_values' => $data->fieldValues,
                'due_rule' => $data->dueRule,
                'fy_end_month' => $data->fyEndMonth,
                'status' => ServiceStatus::Active,
            ])->save();

            $code = 'SVC-'.$service->getKey();
            if (Project::query()->where('client_id', $client->getKey())->where('code', $code)->exists()) {
                throw new DomainException('service_project_code_taken');
            }

            $project->forceFill(['code' => $code])->save();
            $this->audit->record($actor, $service, 'created', metadata: [
                'project_id' => $project->getKey(),
                'assigned_user_id' => $data->assignedUserId,
                'reviewer_user_id' => $data->reviewerUserId,
            ]);

            $this->cycles->create($service, $period, $due, $data->stages);

            event(new ServiceAssigned((int) $service->getKey(), $data->assignedUserId));

            return $service->refresh();
        }, 3);
    }

    private function resolveClient(Authenticatable $actor, OnboardingData $data): Client
    {
        $client = $data->hostClientKey !== null
            ? $this->directory->resolve($data->hostClientKey, $actor)
            : Client::query()->findOrFail($data->clientId);

        return Client::query()->whereKey($client->getKey())->lockForUpdate()->firstOrFail();
    }

    private function validateStaff(OnboardingData $data): void
    {
        $errors = [];

        if (! $this->roleSettings->users(lockSettings: true)->whereKey($data->assignedUserId)->exists()) {
            $errors['assigned_user_id'] = 'The assigned staff member is not eligible.';
        }

        if ($data->reviewerUserId !== null && ! $this->roleSettings->users()->whereKey($data->reviewerUserId)->exists()) {
            $errors['reviewer_user_id'] = 'The reviewer is not eligible.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @param array<string, mixed> $values */
    private function validateFieldValues(?ServiceTemplate $template, array $values): void
    {
        $fields = [];
        foreach ($template === null ? [] : $template->fields as $field) {
            $fields[(string) $field->getAttribute('key')] = $field;
        }

        $errors = [];
        foreach ($values as $key => $value) {
            if (! isset($fields[$key])) {
                $errors["field_values.$key"] = "Unknown field [$key].";
            }
        }

        foreach ($fields as $key => $field) {
            $value = $values[$key] ?? null;

            if ($value === null || $value === '') {
                if ($field->getAttribute('required')) {
                    $errors["field_values.$key"] = $field->getAttribute('label').' is required.';
                }

                continue;
            }

            if (! $this->fieldValueIsValid($field, $value)) {
                $errors["field_values.$key"] = $field->getAttribute('label').' is not a valid '.$field->getAttribute('type')->value.'.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function fieldValueIsValid(TemplateField $field, mixed $value): bool
    {
        $type = $field->getAttribute('type');

        if (! $type instanceof FieldType) {
            return false;
        }

        return match ($type) {
            FieldType::Text => is_string($value),
            FieldType::Number => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
            FieldType::Date => is_string($value) && $this->isDate($value),
            FieldType::Select => is_string($value) && in_array($value, (array) $field->getAttribute('options'), true),
            FieldType::Boolean => is_bool($value),
        };
    }

    private function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function rejectDuplicate(Client $client, OnboardingData $data, Period $period): void
    {
        $duplicate = ClientService::query()
            ->where('client_id', $client->getKey())
            ->where('status', ServiceStatus::Active)
            ->when(
                $data->templateId === null,
                fn ($query) => $query->whereNull('template_id')->where('name', $data->name),
                fn ($query) => $query->where('template_id', $data->templateId),
            )
            ->whereHas('cycles', fn ($cycles) => $cycles
                ->whereIn('status', [CycleStatus::Open, CycleStatus::ClosureRequested])
                ->whereDate('period_start', $period->start->toDateString()))
            ->exists();

        if ($duplicate) {
            throw new DomainException('duplicate_service');
        }
    }

    private function projectName(string $service, string $client): string
    {
        $budget = self::MAX_PROJECT_NAME - mb_strlen(self::PROJECT_NAME_SEPARATOR);

        if (mb_strlen($service) + mb_strlen($client) > $budget) {
            $client = mb_substr($client, 0, max($budget - mb_strlen($service), intdiv($budget, 2)));
            $service = mb_substr($service, 0, $budget - mb_strlen($client));
        }

        return trim($service).self::PROJECT_NAME_SEPARATOR.trim($client);
    }
}
