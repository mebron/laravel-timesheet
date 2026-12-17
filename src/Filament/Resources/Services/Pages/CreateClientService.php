<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Pages;

use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Data\Services\OnboardingData;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\FieldType;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;
use Mebron\Timesheet\Filament\Resources\Services\ServiceTemplateResource;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Models\Services\TemplateField;
use Mebron\Timesheet\Services\ClientServices\Defaults\NullClientDirectory;
use Mebron\Timesheet\Services\ClientServices\OnboardingService;

final class CreateClientService extends CreateRecord
{
    use HasWizard;

    private const string CUSTOM = 'custom';

    protected static string $resource = ClientServiceResource::class;

    /** Inputs the stage plan was last calculated from; a change re-plans the stages on the next visit. */
    public ?string $previewedFor = null;

    private ?ServiceTemplate $templateCache = null;

    protected function afterFill(): void
    {
        $hostClient = request()->query('host_client');

        if (is_string($hostClient) && $hostClient !== '') {
            $this->data['client'] = mb_substr($hostClient, 0, 255);
        }
    }

    /** @return list<Step> */
    public function getSteps(): array
    {
        $t = ClientServiceResource::t(...);

        return [
            Step::make($t('step_client'))->schema([$this->clientSelect()]),
            Step::make($t('step_service'))->schema([
                Select::make('template_id')->label($t('template'))->required()->native(false)->live()
                    ->options(fn (): array => [self::CUSTOM => $t('custom')] + ClientServiceResource::templateOptions())
                    ->afterStateUpdated(fn (?string $state, Set $set) => $this->applyTemplate($state, $set)),
                Grid::make(['sm' => 2])->schema([
                    TextInput::make('name')->label($t('name'))->required()->maxLength(255),
                    Select::make('frequency')->label($t('frequency'))->required()->native(false)->live()
                        ->options(ServiceTemplateResource::enumOptions(Frequency::class)),
                    DatePicker::make('start_date')->label($t('start_date'))->required()->live(),
                    DatePicker::make('end_date')->label($t('end_date'))->afterOrEqual('start_date'),
                    Select::make('fy_end_month')->label($t('fy_end_month'))->native(false)
                        ->options(array_combine(range(1, 12), array_map(fn (int $m): string => CarbonImmutable::createFromDate(2000, $m, 1, 'UTC')->format('F'), range(1, 12)))),
                    DatePicker::make('due_date')->label($t('due_date_override'))->required()
                        ->visible(fn (): bool => ! $this->templateHasDueRule()),
                    TextInput::make('referral_partner')->label($t('referral_partner'))->maxLength(255),
                ]),
                Textarea::make('remarks')->label($t('remarks'))->rows(2)->maxLength(5000),
                Group::make()->statePath('field_values')->columns(['sm' => 2])
                    ->schema(fn (): array => $this->fieldInputs()),
            ]),
            Step::make($t('step_people'))
                ->afterValidation(fn () => $this->planStages())
                ->schema([
                    Grid::make(['sm' => 2])->schema([
                        Select::make('assigned_user_id')->label($t('assignee'))->required()->searchable()
                            ->options(fn (): array => ClientServiceResource::staffOptions()),
                        Select::make('reviewer_user_id')->label($t('reviewer'))->searchable()
                            ->options(fn (): array => ClientServiceResource::staffOptions()),
                    ]),
                ]),
            Step::make($t('step_stages'))->schema([
                TextInput::make('preview_due_date')->label($t('due_date'))->disabled()->dehydrated(false),
                Repeater::make('stages')->label($t('stages'))->helperText($t('stages_help'))
                    ->reorderable()->required()->minItems(1)->defaultItems(0)
                    ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                    ->schema([
                        Grid::make(['sm' => 4])->schema([
                            TextInput::make('name')->label($t('stage_name'))->required()->maxLength(255),
                            DatePicker::make('planned_date')->label($t('planned_date')),
                            Select::make('awaits_client')->label($t('awaits_client'))->native(false)
                                ->options(ServiceTemplateResource::enumOptions(AwaitsClient::class)),
                            Toggle::make('is_filing')->label($t('is_filing'))->inline(false),
                        ]),
                        Hidden::make('offset_days'),
                    ]),
                Actions::make([
                    Action::make('recalculate')->label($t('recalculate'))->link()
                        ->action(fn () => $this->planStages(force: true)),
                ]),
            ]),
        ];
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(OnboardingService::class)->create(
                ClientServiceResource::actor(),
                OnboardingData::fromArray($this->toOnboardingInput($data)),
            );
        } catch (ValidationException $exception) {
            $this->notifyErrors($exception);

            throw ValidationException::withMessages($this->formErrors($exception));
        } catch (DomainException $exception) {
            ClientServiceResource::notifyDomainError($exception);

            throw new Halt;
        }
    }

    protected function onValidationError(ValidationException $exception): void
    {
        parent::onValidationError($exception);

        $this->notifyErrors($exception);
    }

    /** Errors can belong to fields on earlier wizard steps, which are hidden while the last step is shown. */
    private function notifyErrors(ValidationException $exception): void
    {
        Notification::make()->danger()
            ->title(ClientServiceResource::t('fix_errors'))
            ->body(implode("\n", array_merge(...array_values($exception->errors()))))
            ->send();
    }

    /**
     * Calculates the first cycle's due date and stage plan, replacing the stage rows unless they
     * were already planned from the same inputs. Incomplete inputs leave the rows as they are.
     */
    private function planStages(bool $force = false): void
    {
        $data = $this->data ?? [];
        $signature = json_encode([
            $data['template_id'] ?? null, $data['start_date'] ?? null, $data['frequency'] ?? null,
            $data['fy_end_month'] ?? null, $data['due_date'] ?? null,
        ], JSON_THROW_ON_ERROR);
        $named = array_filter((array) ($data['stages'] ?? []), fn (mixed $row): bool => is_array($row) && filled($row['name'] ?? null));

        if (! $force && $signature === $this->previewedFor && $named !== []) {
            return;
        }

        $useRows = $force || $this->template() === null;
        if ($useRows && $named === []) {
            return;
        }

        try {
            $input = $this->toOnboardingInput($data, $useRows ? 'offsets' : 'template');
            $onboarding = OnboardingData::fromArray($input);
            $preview = app(OnboardingService::class)->preview($onboarding);
        } catch (ValidationException) {
            return;
        }

        $rows = [];
        foreach ($preview['stages'] as $index => $stage) {
            $rows[(string) Str::uuid()] = [
                'name' => $stage['name'],
                'planned_date' => $stage['planned_date']?->toDateString(),
                'awaits_client' => $stage['awaits_client'],
                'is_filing' => $stage['is_filing'],
                'offset_days' => $onboarding->stages[$index]['offset_days'] ?? null,
            ];
        }

        $this->data['stages'] = $rows;
        $this->data['preview_due_date'] = $preview['due_date']?->toDateString();
        $this->previewedFor = $signature;
    }

    private function clientSelect(): Select
    {
        $select = Select::make('client')->label(ClientServiceResource::t('client'))->required()->searchable();
        $directory = app(ClientDirectory::class);

        if (! self::hasDirectory($directory)) {
            return $select->options(fn (): array => ClientServiceResource::clientOptions());
        }

        return $select
            ->getSearchResultsUsing(fn (?string $search): array => $directory->search(mb_substr(trim((string) $search), 0, 128)))
            ->getOptionLabelUsing(fn (mixed $value): string => $directory->search((string) $value, 1)[(string) $value] ?? (string) $value);
    }

    /** Whether the host bound a real client directory, so clients are picked by host key. */
    private static function hasDirectory(ClientDirectory $directory): bool
    {
        return ! $directory instanceof NullClientDirectory;
    }

    private function applyTemplate(?string $templateId, Set $set): void
    {
        $this->templateCache = null;
        $set('field_values', []);
        $template = $this->template($templateId);

        if ($template !== null) {
            $set('name', $template->getAttribute('name'));
            $set('frequency', $template->getAttribute('frequency')->value);
        }
    }

    private function template(?string $templateId = null): ?ServiceTemplate
    {
        $templateId ??= isset($this->data['template_id']) ? (string) $this->data['template_id'] : null;

        if ($templateId === null || ! ctype_digit($templateId)) {
            return null;
        }

        if ($this->templateCache?->getKey() !== (int) $templateId) {
            $this->templateCache = ServiceTemplate::query()->with('fields')->whereNull('archived_at')->find((int) $templateId);
        }

        return $this->templateCache;
    }

    private function templateHasDueRule(): bool
    {
        return $this->template()?->getAttribute('due_rule') !== null;
    }

    /** @return list<Field> */
    private function fieldInputs(): array
    {
        $inputs = [];
        $template = $this->template();

        foreach ($template === null ? [] : $template->fields as $field) {
            $inputs[] = $this->fieldInput($field);
        }

        return $inputs;
    }

    private function fieldInput(TemplateField $field): Field
    {
        $key = (string) $field->getAttribute('key');
        $label = (string) $field->getAttribute('label');
        $required = (bool) $field->getAttribute('required');

        return match ($field->getAttribute('type')) {
            FieldType::Number => TextInput::make($key)->label($label)->numeric()->required($required),
            FieldType::Date => DatePicker::make($key)->label($label)->required($required),
            FieldType::Select => Select::make($key)->label($label)->native(false)->required($required)
                ->options(array_combine((array) $field->getAttribute('options'), (array) $field->getAttribute('options'))),
            FieldType::Boolean => Toggle::make($key)->label($label)->inline(false),
            default => TextInput::make($key)->label($label)->maxLength(65535)->required($required),
        };
    }

    /**
     * Shapes the wizard state for `OnboardingData::fromArray`. Stages come from the rows as entered,
     * from the rows with planned dates cleared where an offset can replace them ('offsets'), or are left to the template ('template').
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function toOnboardingInput(array $data, string $stages = 'rows'): array
    {
        $template = $this->template(isset($data['template_id']) ? (string) $data['template_id'] : null);
        $value = fn (string $key): mixed => filled($data[$key] ?? null) ? $data[$key] : null;

        $fieldValues = [];
        foreach ($template === null ? [] : $template->fields as $field) {
            $key = (string) $field->getAttribute('key');
            $fieldValue = $data['field_values'][$key] ?? null;
            if ($fieldValue !== null && $fieldValue !== '') {
                $fieldValues[$key] = $fieldValue;
            }
        }

        $hasDirectory = self::hasDirectory(app(ClientDirectory::class));
        $client = $value('client');

        $input = [
            // Host keys are strings, but the select casts numeric keys such as user ids to integers.
            ($hasDirectory ? 'host_client_key' : 'client_id') => $hasDirectory && $client !== null ? (string) $client : $client,
            'template_id' => $template?->getKey(),
            'name' => $value('name'),
            'start_date' => $value('start_date'),
            'end_date' => $value('end_date'),
            'frequency' => $value('frequency'),
            'assigned_user_id' => $value('assigned_user_id'),
            'reviewer_user_id' => $value('reviewer_user_id'),
            'referral_partner' => $value('referral_partner'),
            'remarks' => $value('remarks'),
            'field_values' => $fieldValues,
            'fy_end_month' => $value('fy_end_month'),
        ];

        if ($template?->getAttribute('due_rule') === null) {
            $input['due_date'] = $value('due_date');
        }

        if ($stages !== 'template') {
            $input['stages'] = array_values(array_map(fn (array $row): array => [
                'name' => $row['name'] ?? null,
                'planned_date' => blank($row['planned_date'] ?? null) || ($stages === 'offsets' && is_numeric($row['offset_days'] ?? null))
                    ? null : $row['planned_date'],
                'offset_days' => is_numeric($row['offset_days'] ?? null) ? (int) $row['offset_days'] : null,
                'is_filing' => (bool) ($row['is_filing'] ?? false),
                'awaits_client' => filled($row['awaits_client'] ?? null) ? $row['awaits_client'] : null,
            ], array_filter((array) ($data['stages'] ?? []), is_array(...))));
        }

        return $input;
    }

    /**
     * Maps service error keys onto wizard state paths.
     *
     * @return array<string, list<string>>
     */
    private function formErrors(ValidationException $exception): array
    {
        $messages = [];

        foreach ($exception->errors() as $key => $errors) {
            $segments = explode('.', $key);

            $segments = match (true) {
                in_array($segments[0], ['host_client_key', 'client_id'], true) => ['client'],
                $segments[0] === 'due_rule' => ['template_id'],
                $segments[0] === 'stages' && isset($segments[1]) && ctype_digit($segments[1]) => [
                    'stages', (string) (array_keys((array) ($this->data['stages'] ?? []))[(int) $segments[1]] ?? $segments[1]),
                    ...array_slice($segments, 2),
                ],
                default => $segments,
            };

            $messages['data.'.implode('.', $segments)][] = implode(' ', $errors);
        }

        return $messages;
    }
}
