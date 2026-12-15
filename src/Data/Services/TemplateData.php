<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\DueAnchor;
use Mebron\Timesheet\Enums\Services\DueUnit;
use Mebron\Timesheet\Enums\Services\FieldType;
use Mebron\Timesheet\Enums\Services\Frequency;

final readonly class TemplateData
{
    /**
     * @param  array{anchor: string, offset: int, unit: string}|null  $dueRule
     * @param  list<array{key: string, label: string, type: string, options: list<string>|null, required: bool}>  $fields
     * @param  list<array{name: string, offset_days: int|null, is_filing: bool, awaits_client: string|null}>  $stages
     * @param  list<array{document_type: string, label: string, required: bool}>  $documents
     * @param  array<string, mixed>|null  $reminderSettings
     */
    public function __construct(
        public string $name,
        public string $code,
        public Frequency $frequency,
        public ?string $description,
        public bool $isCustom,
        public ?array $dueRule,
        public array $fields,
        public array $stages,
        public array $documents,
        public ?array $reminderSettings,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, ?int $ignoreId = null): self
    {
        $types = array_keys(app(DocumentStore::class)->types());
        $reminderConfig = (array) config('timesheet.services.reminders', []);
        $reminderKeys = array_keys($reminderConfig);

        $dueRule = $data['due_rule'] ?? null;
        if ($dueRule === [] || (is_array($dueRule) && in_array($dueRule['anchor'] ?? null, [null, ''], true))) {
            $data['due_rule'] = null;
        }

        $reminderErrors = [];
        if (is_array($data['reminder_settings'] ?? null)) {
            $normalised = [];
            foreach ($data['reminder_settings'] as $key => $value) {
                $default = $reminderConfig[$key] ?? null;
                $parsed = self::normaliseReminder($value, $default);
                if ($parsed === null) {
                    $reminderErrors[] = "Reminder setting [$key] must be ".(is_array($default) ? 'a list of whole days.' : (is_bool($default) ? 'true or false.' : 'a whole number of days.'));
                } else {
                    $normalised[$key] = $parsed;
                }
            }
            $data['reminder_settings'] = $normalised;
        }

        $validated = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:64', Rule::unique('timesheet_service_templates', 'code')->ignore($ignoreId)],
            'frequency' => ['required', Rule::enum(Frequency::class)],
            'description' => ['nullable', 'string'],
            'is_custom' => ['sometimes', 'boolean'],
            'due_rule' => ['nullable', 'array'],
            'due_rule.anchor' => ['required_with:due_rule', Rule::enum(DueAnchor::class)],
            'due_rule.offset' => ['required_with:due_rule', 'integer'],
            'due_rule.unit' => ['required_with:due_rule', Rule::enum(DueUnit::class)],
            'fields' => ['sometimes', 'array'],
            'fields.*.key' => ['required', 'string', 'max:64', 'regex:/\A[a-z][a-z0-9]*(_[a-z0-9]+)*\z/', 'distinct'],
            'fields.*.label' => ['required', 'string', 'max:255'],
            'fields.*.type' => ['required', Rule::enum(FieldType::class)],
            'fields.*.options' => ['nullable', 'array'],
            'fields.*.options.*' => ['required', 'string', 'max:255'],
            'fields.*.required' => ['sometimes', 'boolean'],
            'stages' => ['required', 'array', 'min:1'],
            'stages.*.name' => ['required', 'string', 'max:255'],
            'stages.*.offset_days' => ['nullable', 'integer'],
            'stages.*.is_filing' => ['sometimes', 'boolean'],
            'stages.*.awaits_client' => ['nullable', Rule::enum(AwaitsClient::class)],
            'documents' => ['sometimes', 'array'],
            'documents.*.document_type' => ['required', 'string', Rule::in($types), 'distinct'],
            'documents.*.label' => ['required', 'string', 'max:255'],
            'documents.*.required' => ['sometimes', 'boolean'],
            'reminder_settings' => ['nullable', 'array'],
            'reminder_settings.*' => ['present'],
        ])->after(function ($validator) use ($data, $reminderKeys, $reminderErrors): void {
            foreach ($reminderErrors as $message) {
                $validator->errors()->add('reminder_settings', $message);
            }

            foreach ((array) ($data['fields'] ?? []) as $i => $field) {
                if (is_array($field) && ($field['type'] ?? null) === FieldType::Select->value
                    && (! is_array($field['options'] ?? null) || $field['options'] === [])) {
                    $validator->errors()->add("fields.$i.options", 'A select field needs at least one option.');
                }
            }

            $filing = array_filter((array) ($data['stages'] ?? []), fn ($stage) => is_array($stage) && ! empty($stage['is_filing']));
            if (count($filing) !== 1) {
                $validator->errors()->add('stages', 'Exactly one stage must be the filing stage.');
            }

            foreach (array_keys((array) ($data['reminder_settings'] ?? [])) as $key) {
                if (! in_array($key, $reminderKeys, true)) {
                    $validator->errors()->add('reminder_settings', "Unknown reminder setting [$key].");
                }
            }
        });

        if ($validated->fails()) {
            throw new ValidationException($validated);
        }

        $clean = $validated->validated();

        return new self(
            name: trim((string) $clean['name']),
            code: trim((string) $clean['code']),
            frequency: Frequency::from((string) $clean['frequency']),
            description: isset($clean['description']) ? (string) $clean['description'] : null,
            isCustom: (bool) ($clean['is_custom'] ?? false),
            dueRule: isset($clean['due_rule']) ? [
                'anchor' => (string) $clean['due_rule']['anchor'],
                'offset' => (int) $clean['due_rule']['offset'],
                'unit' => (string) $clean['due_rule']['unit'],
            ] : null,
            fields: array_values(array_map(fn (array $f): array => [
                'key' => (string) $f['key'],
                'label' => (string) $f['label'],
                'type' => (string) $f['type'],
                'options' => ($f['type'] === FieldType::Select->value) ? array_values(array_map('strval', $f['options'])) : null,
                'required' => (bool) ($f['required'] ?? false),
            ], $clean['fields'] ?? [])),
            stages: array_values(array_map(fn (array $s): array => [
                'name' => (string) $s['name'],
                'offset_days' => isset($s['offset_days']) ? (int) $s['offset_days'] : null,
                'is_filing' => (bool) ($s['is_filing'] ?? false),
                'awaits_client' => isset($s['awaits_client']) ? (string) $s['awaits_client'] : null,
            ], $clean['stages'])),
            documents: array_values(array_map(fn (array $d): array => [
                'document_type' => (string) $d['document_type'],
                'label' => (string) $d['label'],
                'required' => (bool) ($d['required'] ?? true),
            ], $clean['documents'] ?? [])),
            reminderSettings: $clean['reminder_settings'] ?? null,
        );
    }

    /**
     * Normalises a reminder override to the type of its config default; null when it does not fit.
     *
     * @return int|bool|list<int>|null
     */
    private static function normaliseReminder(mixed $value, mixed $default): int|bool|array|null
    {
        if (is_bool($default)) {
            return match (true) {
                is_bool($value) => $value,
                in_array($value, [1, '1', 'true'], true) => true,
                in_array($value, [0, '0', 'false'], true) => false,
                default => null,
            };
        }

        $parts = is_array($value) ? $value : (is_string($value) ? explode(',', $value) : [$value]);
        $days = [];
        foreach ($parts as $part) {
            $part = is_string($part) ? trim($part) : $part;
            $whole = is_int($part) || (is_string($part) && preg_match('/\A[0-9]+\z/', $part) === 1);
            if (! $whole || (int) $part < 1) {
                return null;
            }
            $days[] = (int) $part;
        }

        if ($days === []) {
            return null;
        }

        if (is_array($default)) {
            return $days;
        }

        return count($days) === 1 && ! is_array($value) ? $days[0] : null;
    }
}
