<?php

namespace App\Modules\Commercial\Http\Controllers\Public;

use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use Illuminate\Routing\Controller;

/** Settings of the website request form (POST contact/request-demo). Never calculates or returns a price. */
class IntakeController extends Controller
{
    use Responds;

    public function config()
    {
        $c = config('commercial.intake');

        return $this->ok('Intake configuration.', [
            'website_message' => $c['website_message'],
            'sources' => [
                ['value' => 'start_pilot', 'label' => 'Start a Pilot', 'description' => 'You are ready to test a defined program.'],
                ['value' => 'request_proposal', 'label' => 'Request a Proposal', 'description' => 'You want scope and pricing first.'],
            ],
            'captcha' => ['provider' => $c['captcha']['provider'] ?? 'none', 'site_key' => $c['captcha']['site_key'] ?? null],
            'honeypot_field' => 'website',
        ]);
    }
}
