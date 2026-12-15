<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Exports\Services;

use Dompdf\Dompdf;
use Dompdf\Options as PdfOptions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Data\Services\ServiceReportFilters;
use Mebron\Timesheet\Enums\ExportFormat;
use Mebron\Timesheet\Enums\Services\ServiceReport;
use Mebron\Timesheet\Exports\TemporaryExport;
use Mebron\Timesheet\Services\ClientServices\ServiceReportService;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final readonly class ServiceReportDownload
{
    public function __construct(
        private ServiceReportService $reports,
        private Filesystem $files,
    ) {}

    public function xlsx(Authenticatable $actor, ServiceReport $report, ServiceReportFilters $filters): StreamedResponse
    {
        return $this->download($actor, $report, $filters, ExportFormat::Xlsx);
    }

    public function pdf(Authenticatable $actor, ServiceReport $report, ServiceReportFilters $filters): StreamedResponse
    {
        return $this->download($actor, $report, $filters, ExportFormat::Pdf);
    }

    private function download(Authenticatable $actor, ServiceReport $report, ServiceReportFilters $filters, ExportFormat $format): StreamedResponse
    {
        $data = $this->reports->rows($actor, $report, $filters);
        $limit = (int) config('timesheet.export_limits.max_rows');

        if ($format === ExportFormat::Pdf) {
            $limit = min($limit, (int) config('timesheet.export_limits.pdf_max_rows'));
        }

        if (count($data['rows']) > $limit) {
            throw ValidationException::withMessages(['rows' => (string) __('timesheet::reports.row_limit', ['rows' => $limit])]);
        }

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
                ExportFormat::Xlsx => $this->writeXlsx($path, $directory, $data),
                ExportFormat::Pdf => $this->writePdf($path, $directory, $report, $filters, $data),
            };
        } catch (Throwable $exception) {
            $this->files->delete($path);

            throw $exception;
        }

        $delete = new TemporaryExport($path, $this->files);

        return response()->streamDownload(function () use ($delete): void {
            try {
                $delete->stream();
            } finally {
                $delete->remove();
            }
        }, 'service-'.str_replace('_', '-', $report->value).'.'.$format->value, [
            'Content-Type' => $format->mimeType(),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array{columns: list<string>, rows: list<list<scalar|null>>} $data */
    private function writeXlsx(string $path, string $directory, array $data): void
    {
        $options = new XlsxOptions;
        $options->setTempFolder($directory);
        $writer = new Writer($options);
        $writer->openToFile($path);

        try {
            $writer->addRow($this->row($data['columns']));

            foreach ($data['rows'] as $row) {
                $writer->addRow($this->row($row));
            }
        } finally {
            $writer->close();
        }
    }

    /** @param array{columns: list<string>, rows: list<list<scalar|null>>} $data */
    private function writePdf(string $path, string $directory, ServiceReport $report, ServiceReportFilters $filters, array $data): void
    {
        $options = (new PdfOptions)
            ->setChroot($directory)
            ->setTempDir($directory)
            ->setFontCache($directory)
            ->setDefaultFont('DejaVu Sans')
            ->setAllowedProtocols(['file://'])
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false);

        $document = new Dompdf($options);
        $document->setPaper('A4', 'landscape');
        $document->loadHtml(view('timesheet::exports.service-report', [
            'title' => $report->title(), 'filters' => $filters, 'columns' => $data['columns'], 'rows' => $data['rows'],
        ])->render(), 'UTF-8');
        $document->render();

        if (file_put_contents($path, $document->output()) === false) {
            throw new RuntimeException('Cannot write the generated PDF.');
        }
    }

    /** @param list<scalar|null> $values */
    private function row(array $values): Row
    {
        return new Row(array_map(
            static fn (mixed $value): Cell => match (true) {
                $value === null => new StringCell('', null),
                is_string($value) => new StringCell($value, null),
                default => Cell::fromValue($value),
            },
            $values,
        ));
    }
}
