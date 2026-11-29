<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Exports;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Filesystem\Filesystem;
use Mebron\Timesheet\Data\ReportFilters;
use Mebron\Timesheet\Enums\ExportFormat;
use Mebron\Timesheet\Services\ReportService;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final readonly class ReportDownload
{
    public function __construct(
        private ReportService $reports,
        private Filesystem $files,
        private XlsxReportWriter $xlsx,
        private PdfReportWriter $pdf,
    ) {}

    public function download(Authenticatable $actor, ReportFilters $filters, ExportFormat $format): StreamedResponse
    {
        $snapshot = $this->reports->exportSnapshot(
            $actor, $filters, $format === ExportFormat::Pdf ? (int) config('timesheet.export_limits.pdf_max_rows') : null,
        );
        $directory = storage_path('app/private/timesheet-exports');
        $this->files->ensureDirectoryExists($directory, 0700);
        $path = tempnam($directory, 'ts-');
        if ($path === false || dirname($path) !== realpath($directory)) {
            if (is_string($path)) {
                $this->files->delete($path);
            }
            throw new RuntimeException('Cannot allocate a private export file.');
        }

        try {
            match ($format) {
                ExportFormat::Xlsx => $this->xlsx->write($path, $directory, $snapshot),
                ExportFormat::Pdf => $this->pdf->write($path, $directory, $snapshot),
            };
            $ids = array_values($snapshot->entries->pluck('id')->map(intval(...))->all());
            $this->reports->authorizeDownload($actor, $ids);
        } catch (Throwable $exception) {
            $this->files->delete($path);
            throw $exception;
        }

        // Remove the file on destruction even when the response is discarded without streaming.
        $delete = new TemporaryExport($path, $this->files);

        return response()->streamDownload(function () use ($actor, $ids, $delete): void {
            try {
                $this->reports->authorizeDownload($actor, $ids);
                $delete->stream();
            } finally {
                $delete->remove();
            }
        }, 'timesheet-'.$filters->from.'-'.$filters->to.'.'.$format->value, [
            'Content-Type' => $format->mimeType(),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
