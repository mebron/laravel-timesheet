<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\DueAnchor;
use Mebron\Timesheet\Enums\Services\DueUnit;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Models\Services\ServiceTemplate;

final readonly class OnboardingData
{
    /**
     * @param  array<string, mixed>  $fieldValues
     * @param  array{anchor: string, offset: int, unit: string}|null  $dueRule
     * @param  list<array{name: string, planned_date: ?CarbonImmutable, offset_days: ?int, is_filing: bool, awaits_client: ?string}>  $stages
     */
    public function __construct(
        public ?string $hostClientKey,
        public ?int $clientId,
        public ?int $templateId,
        public string $name,
        public CarbonImmutable $startDate,
        public ?CarbonImmutable $endDate,
        public Frequency $frequency,
        public int $assignedUserId,
        public ?int $reviewerUserId,
        public ?string $referralPartner,
        public ?string $remarks,
        public array $fieldValues,
        public ?array $dueRule,
        public ?int $fyEndMonth,
        public ?CarbonImmutable $dueDateOverride,
        public array $stages,
    ) {}

    /**
     * Name, frequency, due rule and stages default to the template's when the keys are absent.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $template = is_numeric($data['template_id'] ?? null)
            ? ServiceTemplate::query()->with('stages')->whereNull('archived_at')->find((int) $data['template_id'])
            : null;

        if ($template !== null) {
            $data += [
                'name' => $template->getAttribute('name'),
                'frequency' => $template->getAttribute('frequency')->value,
                'due_rule' => $template->getAttribute('due_rule'),
                'stages' => $template->stages->map(fn ($stage): array => [
                    'name' => $stage->getAttribute('name'),
                    'offset_days' => $stage->getAttribute('offset_days'),
                    'is_filing' => $stage->getAttribute('is_filing'),
                    'awaits_client' => $stage->getAttribute('awaits_client')?->value,
                ])->all(),
            ];
        }

        $validator = Validator::make($data, [
            'host_client_key' => ['nullable', 'string', 'max:255', 'required_without:client_id', 'prohibits:client_id'],
            'client_id' => ['nullable', 'integer', 'required_without:host_client_key', Rule::exists('timesheet_clients', 'id')],
            'template_id' => ['nullable', 'integer', Rule::exists('timesheet_service_templates', 'id')->whereNull('archived_at')],
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'frequency' => ['required', Rule::enum(Frequency::class)],
            'assigned_user_id' => ['required', 'integer'],
            'reviewer_user_id' => ['nullable', 'integer'],
            'referral_partner' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string'],
            'field_values' => ['sometimes', 'array'],
            'due_rule' => ['nullable', 'array'],
            'due_rule.anchor' => ['required_with:due_rule', Rule::enum(DueAnchor::class)],
            'due_rule.offset' => ['required_with:due_rule', 'integer'],
            'due_rule.unit' => ['required_with:due_rule', Rule::enum(DueUnit::class)],
            'fy_end_month' => ['nullable', 'integer', 'between:1,12'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'required_without:due_rule'],
            'stages' => ['required', 'array', 'min:1'],
            'stages.*.name' => ['required', 'string', 'max:255'],
            'stages.*.planned_date' => ['nullable', 'date_format:Y-m-d'],
            'stages.*.offset_days' => ['nullable', 'integer'],
            'stages.*.is_filing' => ['sometimes', 'boolean'],
            'stages.*.awaits_client' => ['nullable', Rule::enum(AwaitsClient::class)],
        ])->after(function ($validator) use ($data): void {
            $filing = array_filter((array) ($data['stages'] ?? []), fn ($stage) => is_array($stage) && ! empty($stage['is_filing']));
            if (count($filing) !== 1) {
                $validator->errors()->add('stages', 'Exactly one stage must be the filing stage.');
            }

            $anchor = is_array($data['due_rule'] ?? null) ? ($data['due_rule']['anchor'] ?? null) : null;
            if ($anchor === DueAnchor::FyEnd->value && empty($data['fy_end_month']) && empty($data['due_date'])) {
                $validator->errors()->add('fy_end_month', 'A financial year end month is required for this due-date rule.');
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $clean = $validator->validated();
        $date = fn (mixed $value): ?CarbonImmutable => is_string($value) && $value !== ''
            ? CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC') ?: null
            : null;

        return new self(
            hostClientKey: isset($clean['host_client_key']) ? (string) $clean['host_client_key'] : null,
            clientId: isset($clean['client_id']) ? (int) $clean['client_id'] : null,
            templateId: isset($clean['template_id']) ? (int) $clean['template_id'] : null,
            name: trim((string) $clean['name']),
            startDate: $date($clean['start_date']) ?? throw new LogicException('Validated start date.'),
            endDate: $date($clean['end_date'] ?? null),
            frequency: Frequency::from((string) $clean['frequency']),
            assignedUserId: (int) $clean['assigned_user_id'],
            reviewerUserId: isset($clean['reviewer_user_id']) ? (int) $clean['reviewer_user_id'] : null,
            referralPartner: isset($clean['referral_partner']) ? trim((string) $clean['referral_partner']) : null,
            remarks: isset($clean['remarks']) ? (string) $clean['remarks'] : null,
            fieldValues: (array) ($data['field_values'] ?? []),
            dueRule: isset($clean['due_rule']) ? [
                'anchor' => (string) $clean['due_rule']['anchor'],
                'offset' => (int) $clean['due_rule']['offset'],
                'unit' => (string) $clean['due_rule']['unit'],
            ] : null,
            fyEndMonth: isset($clean['fy_end_month']) ? (int) $clean['fy_end_month'] : null,
            dueDateOverride: $date($clean['due_date'] ?? null),
            stages: array_values(array_map(fn (array $stage): array => [
                'name' => trim((string) $stage['name']),
                'planned_date' => $date($stage['planned_date'] ?? null),
                'offset_days' => isset($stage['offset_days']) ? (int) $stage['offset_days'] : null,
                'is_filing' => (bool) ($stage['is_filing'] ?? false),
                'awaits_client' => isset($stage['awaits_client']) ? (string) $stage['awaits_client'] : null,
            ], $clean['stages'])),
        );
    }
}
