<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use Dompdf\Dompdf;
use Dompdf\Options;

final class ReportPdf
{
    public static function render(string $html, string $storage): string
    {
        $fonts = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'templates'.DIRECTORY_SEPARATOR.'report_fonts';
        $cache = rtrim($storage, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'pdf-cache';
        foreach (['installed-fonts.json', 'Sarabun-Regular.ttf', 'Sarabun-Regular.ufm', 'Sarabun-Bold.ttf', 'Sarabun-Bold.ufm'] as $file) {
            if (!is_readable($fonts.DIRECTORY_SEPARATOR.$file)) {
                throw new \RuntimeException('A required report font is missing.');
            }
        }
        if ((!is_dir($cache) && !@mkdir($cache, 0700) && !is_dir($cache)) || is_link($cache) || !is_writable($cache)) {
            throw new \RuntimeException('Cannot create private PDF cache.');
        }

        $options = new Options();
        $options->setChroot([$fonts]);
        $options->setFontDir($fonts);
        $options->setFontCache($cache);
        $options->setTempDir($cache);
        $options->setDefaultFont('sarabun');
        $options->setDefaultMediaType('print');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        return $pdf->output();
    }
}
