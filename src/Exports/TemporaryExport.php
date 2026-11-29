<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Exports;

use Illuminate\Filesystem\Filesystem;
use RuntimeException;

/** @internal */
final class TemporaryExport
{
    private bool $removed = false;

    public function __construct(private readonly string $path, private readonly Filesystem $files) {}

    public function __destruct()
    {
        $this->remove();
    }

    public function stream(): void
    {
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot read the generated export.');
        }

        try {
            fpassthru($handle);
        } finally {
            fclose($handle);
        }
    }

    public function remove(): void
    {
        if (! $this->removed) {
            $this->removed = $this->files->delete($this->path);
        }
    }
}
