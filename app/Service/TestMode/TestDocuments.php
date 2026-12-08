<?php

namespace App\Service\TestMode;

use Illuminate\Http\UploadedFile;

/**
 * Files for generated applications: multi-page PDFs with real business text (so the AI review reads, and pays for,
 * real content), a beneficiary CSV and a photo. Written to a temporary folder and handed to the real upload code as
 * UploadedFile objects. Pure PHP (no mbstring, no PDF library) so it runs on the PHP 8.1 server.
 */
class TestDocuments
{
    private const LINES_PER_PAGE = 46;
    private const WRAP = 92;

    private string $dir;

    /** @var array{files:int, pages:int, chars:int} */
    public array $totals = ['files' => 0, 'pages' => 0, 'chars' => 0];

    public function __construct(private TestBusiness $business)
    {
        $this->dir = storage_path('app/test-mode/'.bin2hex(random_bytes(6)));
        if (! is_dir($this->dir)) mkdir($this->dir, 0775, true);
    }

    /** A PDF document of `$pages` pages about this business: the kind is used for the title and the sections. */
    public function pdf(string $kind, int $pages): UploadedFile
    {
        $pages = max(1, $pages);
        $lines = $this->business->documentLines($kind, $pages * self::LINES_PER_PAGE);
        $wrapped = [];
        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap($line, self::WRAP, "\n", true)) as $w) $wrapped[] = $w;
        }
        $chunks = array_chunk($wrapped, self::LINES_PER_PAGE);
        $chunks = array_slice($chunks, 0, $pages);
        $name = $this->slug($kind).'.pdf';

        return $this->file($name, self::multiPagePdf($chunks), 'application/pdf', count($chunks), strlen(implode("\n", $wrapped)));
    }

    /** A beneficiary / customer list. */
    public function csv(string $kind, int $rows): UploadedFile
    {
        $out = "name,gender,county,phone,role,monthly_income_kes\n";
        for ($i = 1; $i <= max(5, $rows); $i++) {
            $out .= implode(',', [$this->business->personName(), ['F', 'M'][$i % 2], $this->business->county(), '07'.random_int(10000000, 99999999), ['farmer', 'trader', 'staff', 'supplier'][$i % 4], random_int(8, 60) * 1000])."\n";
        }

        return $this->file($this->slug($kind).'.csv', $out, 'text/csv', 1, strlen($out));
    }

    /** A photo (a picture with a caption; GD when the server has it, otherwise a bundled sample). */
    public function photo(string $kind): UploadedFile
    {
        $caption = $this->business->name.' - '.$kind;
        if (function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor(960, 640);
            $top = [random_int(30, 90), random_int(90, 150), random_int(60, 120)];
            for ($y = 0; $y < 640; $y += 8) {
                $shade = imagecolorallocate($img, min(255, $top[0] + intdiv($y, 6)), min(255, $top[1] + intdiv($y, 8)), min(255, $top[2] + intdiv($y, 10)));
                imagefilledrectangle($img, 0, $y, 960, $y + 8, $shade);
            }
            imagestring($img, 5, 30, 590, $caption, imagecolorallocate($img, 255, 255, 255));
            ob_start();
            imagejpeg($img, null, 82);
            $bytes = (string) ob_get_clean();
            imagedestroy($img);
        } else {
            $bytes = (string) file_get_contents(resource_path('test_mode/sample-photo.jpg'));
        }

        return $this->file($this->slug($kind).'.jpg', $bytes, 'image/jpeg', 0, 0);
    }

    /** Removes the temporary folder (the upload code has copied the files by then). */
    public function cleanup(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) @unlink($file);
        @rmdir($this->dir);
    }

    private function file(string $name, string $bytes, string $mime, int $pages, int $chars): UploadedFile
    {
        $path = $this->dir.'/'.$this->totals['files'].'-'.$name;
        file_put_contents($path, $bytes);
        $this->totals['files']++;
        $this->totals['pages'] += $pages;
        $this->totals['chars'] += $chars;

        // test=true: a file made here, not received from a browser (move() then works without is_uploaded_file)
        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function slug(string $value): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');

        return ($slug !== '' ? substr($slug, 0, 40) : 'document').'-'.substr($this->business->slug(), 0, 30);
    }

    /**
     * A PDF with one text page per chunk of lines (Helvetica, A4-ish letter). Plain ASCII; other characters are replaced.
     *
     * @param  array<int, array<int, string>>  $pages
     */
    public static function multiPagePdf(array $pages): string
    {
        if ($pages === []) $pages = [['']];
        $count = count($pages);
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $font = 3;
        $objects[$font] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $next = 4;
        foreach ($pages as $lines) {
            $stream = "BT\n/F1 10 Tf\n56 750 Td\n15 TL\n";
            foreach ($lines as $line) {
                $ascii = (string) preg_replace('/[^\x20-\x7E]/', '-', (string) $line);
                $stream .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii).") Tj\nT*\n";
            }
            $stream .= 'ET';
            $pageId = $next++;
            $contentId = $next++;
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents {$contentId} 0 R /Resources << /Font << /F1 {$font} 0 R >> >> >>";
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
            $kids[] = "{$pageId} 0 R";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids)."] /Count {$count} >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($id = 1; $id < $size; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }

        return $pdf."trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
