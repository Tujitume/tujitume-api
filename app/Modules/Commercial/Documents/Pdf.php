<?php

namespace App\Modules\Commercial\Documents;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** dompdf rendering into private storage; links are temporary signed URLs (never public paths). */
class Pdf
{
    public static function render(string $view, array $data): string
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        // Font metrics cache outside vendor/, which the web user may not be able to write
        $cache = storage_path('framework/cache/dompdf');
        if (is_dir($cache) || @mkdir($cache, 0775, true)) $options->set('fontCache', $cache);
        $html = view($view, $data)->render();

        // Without ext-mbstring its polyfill raises iconv notices while a font's display name is read (harmless for the
        // document), and Laravel would turn them into exceptions. Everything else still reaches the normal handler.
        $previous = set_error_handler(function (int $no, string $message, string $file = '', int $line = 0) use (&$previous) {
            if (str_starts_with($message, 'iconv')) return true;

            return $previous ? $previous($no, $message, $file, $line) : false;
        });
        try {
            $pdf = new Dompdf($options);
            $pdf->loadHtml($html);
            $pdf->setPaper('A4');
            $pdf->render();
            self::footer($pdf);

            return (string) $pdf->output();
        } finally {
            restore_error_handler();
        }
    }

    /** Every page, as the app's PDF exports: a rule, then Printed at · Page x of y · Powered by Tujitume. */
    private static function footer(Dompdf $pdf): void
    {
        $canvas = $pdf->getCanvas();
        $metrics = $pdf->getFontMetrics();
        $regular = $metrics->getFont('DejaVu Sans');
        $bold = $metrics->getFont('DejaVu Sans', 'bold');
        [$width, $height] = [$canvas->get_width(), $canvas->get_height()];
        $margin = 34; // 12 mm
        $y = $height - 30;
        $muted = [0.392, 0.455, 0.545];
        $ink = [0.059, 0.09, 0.165];
        $size = 7;

        $canvas->page_line($margin, $height - 40, $width - $margin, $height - 40, [0.796, 0.835, 0.882], 0.5);
        $printed = 'Printed at '.now()->timezone('Africa/Nairobi')->format('D, j M Y, H:i');
        $canvas->page_text($margin, $y, $printed, $regular, $size, $muted);
        $pageText = 'Page {PAGE_NUM} of {PAGE_COUNT}';
        $canvas->page_text(($width - $metrics->getTextWidth('Page 00 of 00', $regular, $size)) / 2, $y, $pageText, $regular, $size, $muted);
        $brandWidth = $metrics->getTextWidth('Tujitume', $bold, $size);
        $poweredWidth = $metrics->getTextWidth('Powered by ', $regular, $size);
        $canvas->page_text($width - $margin - $brandWidth - $poweredWidth, $y, 'Powered by ', $regular, $size, $muted);
        $canvas->page_text($width - $margin - $brandWidth, $y, 'Tujitume', $bold, $size, $ink);
    }

    public static function disk()
    {
        return Storage::disk((string) config('commercial.storage_disk', 's3'));
    }

    public static function put(string $path, string $bytes): string
    {
        self::disk()->put($path, $bytes, ['visibility' => 'private']);

        return $path;
    }

    public static function signedUrl(string $type, int $id): string
    {
        return URL::temporarySignedRoute('commercial.files.download', now()->addMinutes((int) config('commercial.pdf_url_minutes', 10)), ['type' => $type, 'id' => $id]);
    }
}
