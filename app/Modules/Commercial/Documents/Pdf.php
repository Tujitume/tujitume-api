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
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view($view, $data)->render());
        $pdf->setPaper('A4');
        $pdf->render();

        return (string) $pdf->output();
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
