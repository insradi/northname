<?php

use App\Legal\LegalPdf;
use App\Support\Pdf;
use Illuminate\Support\Facades\File;

/*
 * PDFs of a release that was built without tests, as `northname update` and a rebuild after a recovery make it (P76): the app
 * may write to its storage and nowhere in the release.
 */

it('writes what it needs for a PDF into the storage, and nothing into the release', function () {
    $folder = storage_path('framework/pdf-fonts');
    File::deleteDirectory($folder);
    $before = File::files(base_path('vendor/dompdf/dompdf/lib/fonts'));

    expect(app(LegalPdf::class)->render('sv'))->toStartWith('%PDF')
        ->and(File::directories($folder))->toHaveCount(1)
        ->and(File::glob($folder.'/*/hanken_*'))->not->toBe([])
        ->and(array_map(fn ($file): string => $file->getFilename(), File::files(base_path('vendor/dompdf/dompdf/lib/fonts'))))
        ->toBe(array_map(fn ($file): string => $file->getFilename(), $before));
});

it('forgets the fonts of releases that are long gone', function () {
    $all = storage_path('framework/pdf-fonts');
    File::deleteDirectory($all);
    File::ensureDirectoryExists($all.'/old');
    File::ensureDirectoryExists($all.'/recent');
    touch($all.'/old', now()->subMonths(2)->getTimestamp());

    Pdf::fromHtml('<p>Hello</p>');

    expect(File::isDirectory($all.'/old'))->toBeFalse()
        ->and(File::isDirectory($all.'/recent'))->toBeTrue();
});
