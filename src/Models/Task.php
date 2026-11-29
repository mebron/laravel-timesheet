<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Database\Factories\TaskFactory;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

#[UseFactory(TaskFactory::class)]
final class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    use UsesUtcTimestamps;

    protected $table = 'timesheet_tasks';

    /** @return BelongsToMany<Model&Authenticatable, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(app(HostUser::class)->model()::class, 'timesheet_task_user', relatedPivotKey: 'user_id')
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

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
