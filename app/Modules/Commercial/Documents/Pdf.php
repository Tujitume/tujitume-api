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

            return (string) $pdf->output();
        } finally {
            restore_error_handler();
        }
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
