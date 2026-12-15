<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;

/** A file stored by the local deliverable publisher; its id is the deliverable reference. */
final class PublishedFile extends Model
{
    use UsesUtcTimestamps;

    protected $table = 'timesheet_published_files';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'visible_to_client' => 'boolean',
        ];
    }
}
