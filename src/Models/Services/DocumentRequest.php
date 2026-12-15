<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;

final class DocumentRequest extends Model
{
    use UsesUtcTimestamps;

    protected $table = 'timesheet_document_requests';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'status' => DocumentRequestStatus::class,
            'is_renewal' => 'boolean',
            'requested_at' => UtcDateTime::class,
            'received_at' => UtcDateTime::class,
            'last_reminded_at' => UtcDateTime::class,
        ];
    }

    /** @return BelongsTo<ServiceCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(ServiceCycle::class, 'cycle_id');
    }
}
