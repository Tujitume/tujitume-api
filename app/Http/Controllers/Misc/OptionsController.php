<?php

namespace App\Http\Controllers\Misc;

use App\Http\Controllers\Controller;
use App\Support\Options;
use Illuminate\Http\Request;

/** GET /api/v1/options: every shared option list of the app (config/options.php), public, cached by ETag. */
class OptionsController extends Controller
{
    public function index(Request $request)
    {
        $data = Options::forClients();
        $etag = '"'.sha1(json_encode($data)).'"';
        if ($request->header('If-None-Match') === $etag) {
            return response('', 304)->header('ETag', $etag);
        }

        return response()->json(['data' => $data])
            ->header('ETag', $etag)
            ->header('Cache-Control', 'public, max-age=300');
    }
}
