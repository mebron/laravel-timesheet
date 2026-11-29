<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models;

use DomainException;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Database\Factories\ClientFactory;
use Mebron\Timesheet\Enums\ClientType;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;

#[UseFactory(ClientFactory::class)]
final class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    use UsesUtcTimestamps;

    public const string INTERNAL_CODE = 'INTERNAL';

    protected $table = 'timesheet_clients';

    protected static function booted(): void
    {
        self::saving(function (Client $client): void {
            $wasInternal = $client->getRawOriginal('type') === ClientType::Internal->value;

            if ($wasInternal && $client->isDirty(['code', 'type', 'archived_at'])) {
                throw new DomainException('The internal client code, type and archive status are protected.');
            }

            if (! $wasInternal && ($client->getAttribute('type') === ClientType::Internal
                || strtoupper((string) $client->getAttribute('code')) === self::INTERNAL_CODE)) {
                throw new DomainException('The internal client code and type are reserved.');
            }
        });

        self::deleting(function (Client $client): void {
            if ($client->getRawOriginal('type') === ClientType::Internal->value) {
                throw new DomainException('The internal client cannot be deleted.');
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'archived_at' => UtcDateTime::class,
            'type' => ClientType::class,
        ];
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }
}
