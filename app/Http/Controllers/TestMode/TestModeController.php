<?php

namespace App\Http\Controllers\TestMode;

use App\Http\Controllers\Controller;
use App\Service\TestMode\TestMode;

/**
 * GET /api/v1/test-mode: whether Test Mode is on, so the app can show its bar and fill forms. Public (the request and
 * apply pages are open to guests); it only tells on or off.
 */
class TestModeController extends Controller
{
    public function status()
    {
        $settings = TestMode::settings();

        return response()->json([
            'enabled' => $settings['enabled'],
            'max_applications' => $settings['enabled'] ? (int) config('test_mode.max_applications', 50) : null,
            'max_simulation_applications' => $settings['enabled'] ? (int) config('test_mode.max_simulation_applications', 500) : null,
            // Whether an admin set a default mailbox for generated applicants (the address itself is not shown here)
            'has_default_mailbox' => $settings['enabled'] && filled($settings['email']),
        ])->header('Cache-Control', 'no-store');
    }
}
