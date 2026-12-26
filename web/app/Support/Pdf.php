<?php

namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/**
 * Pages as PDF: invoices (P35), the terms (P50) and the yearly report (P54). Everything a document needs is on this server;
 * nothing is ever fetched while rendering.
 *
 * dompdf writes down what it has worked out about our fonts. Left alone it does so beside its own files, in the release,
 * where the app may not write. Where the tests had run before, they had left those files there, so only a release built
 * without them failed (P76).
 */
final class Pdf
{
    public static function fromHtml(string $html): string
    {
        $fonts = self::fontFolder();

        $options = new Options;
        $options->setChroot([resource_path('brand'), public_path('brand')]);
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setFontDir($fonts);
        $options->setFontCache($fonts);

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * One for each release, because the files say where its fonts are. Those of releases long gone go when a new one comes.
     */
    private static function fontFolder(): string
    {
        $all = storage_path('framework/pdf-fonts');
        $folder = $all.'/'.substr(sha1(base_path()), 0, 12);

        if (! is_dir($folder)) {
            File::ensureDirectoryExists($folder);

            foreach (File::directories($all) as $other) {
                if ($other !== $folder && File::lastModified($other) < now()->subMonth()->getTimestamp()) {
                    File::deleteDirectory($other);
                }
            }
        }

        return $folder;
    }
}
