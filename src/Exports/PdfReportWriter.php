<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Exports;

use Dompdf\Dompdf;
use Dompdf\Options;
use Mebron\Timesheet\Data\ExportSnapshot;
use RuntimeException;

final class PdfReportWriter
{
    public function write(string $path, string $tempDirectory, ExportSnapshot $snapshot): void
    {
        $options = (new Options)
            ->setChroot($tempDirectory)
            ->setTempDir($tempDirectory)
            ->setFontCache($tempDirectory)
            ->setDefaultFont('DejaVu Sans')
            ->setAllowedProtocols(['file://'])
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false);

        $document = new Dompdf($options);
        $document->setPaper('A4', 'portrait');
        $document->loadHtml(view('timesheet::exports.report', ['snapshot' => $snapshot])->render(), 'UTF-8');
        $document->render();

        $canvas = $document->getCanvas();
        $font = $document->getFontMetrics()->getFont('DejaVu Sans') ?? throw new RuntimeException('The bundled PDF font is missing.');
        $canvas->page_text($canvas->get_width() - 74, $canvas->get_height() - 29, '{PAGE_NUM} / {PAGE_COUNT}', $font, 8, [0.32, 0.36, 0.42]);

        if (file_put_contents($path, $document->output()) === false) {
            throw new RuntimeException('Cannot write the generated PDF.');
        }
    }
}
