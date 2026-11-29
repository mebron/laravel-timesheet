<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Database\Factories\ProjectFactory;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

#[UseFactory(ProjectFactory::class)]
final class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    use UsesUtcTimestamps;

    protected $table = 'timesheet_projects';

    /** @return BelongsToMany<Model&Authenticatable, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(app(HostUser::class)->model()::class, 'timesheet_project_user', relatedPivotKey: 'user_id')
            ->withTimestamps();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'archived_at' => UtcDateTime::class,
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }
}
