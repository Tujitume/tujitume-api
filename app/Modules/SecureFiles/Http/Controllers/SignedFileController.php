<?php

namespace App\Modules\SecureFiles\Http\Controllers;

use App\Modules\Access\AccessRefused;
use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\SecureFiles;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/v1/secure-files/{uuid}?expires=..&signature=..[&inline=1]: a link made by SecureFiles::signedUrl after a
 * module authorized the person. The 'signed' middleware refuses a changed or expired link (403); no sign-in needed.
 */
class SignedFileController extends Controller
{
    public function show(Request $request, string $file): Response
    {
        $stored = StoredFile::query()->where('uuid', $file)->first();
        if (! $stored) {
            throw new AccessRefused('File not found.', 'not_found', 404);
        }

        return SecureFiles::download($stored, null, $request->boolean('inline'));
    }
}
