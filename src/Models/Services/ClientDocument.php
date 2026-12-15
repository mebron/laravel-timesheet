<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

final class ClientDocument extends Model
{
    use UsesUtcTimestamps;

    protected $table = 'timesheet_client_documents';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'expires_on' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'uploaded_by');
    }
}
