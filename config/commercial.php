<?php

/*
 * Commercial module (app/Modules/Commercial): pilot pricing, proposals, contracts, AI credits, metering and invoices.
 * Everything is behind these switches. Metering and enforcement are separate; enforcement is OFF by default.
 * Business numbers (margins, minimum subscription, contingency, allocations, reference costs, credit expiry) are NOT
 * here: they live in an approved `commercial_policies` version and block approval while missing.
 */
return [
    // Loads routes, schedule, hooks. Off → the platform behaves exactly as without the module.
    'enabled' => (bool) env('COMMERCIAL_ENABLED', false),

    // Record usage events (cost + credits) for every AI/OCR action. Never blocks anything.
    'metering' => (bool) env('COMMERCIAL_METERING', false),

    // off | warn | enforce. Per-organization overrides live in commercial_org_flags.enforcement.
    'enforcement' => env('COMMERCIAL_ENFORCEMENT', 'off'),

    // Q-UNCONTRACTED: organizations without an active contract → allow and meter in shadow.
    'uncontracted' => 'allow_shadow',

    'base_currency' => 'USD',
    'display_currencies' => ['USD', 'KES'],

    // FX source for USD→KES snapshots (commercial_fx_rates). Staff can also enter a rate manually.
    'fx' => [
        'source_url' => env('COMMERCIAL_FX_URL', 'https://api.frankfurter.dev/v2/rates?base=USD'),
        'max_age_hours' => 24,
    ],

    // Feature flag: future Bronze/Silver/Gold templates stay inactive; no public pricing endpoint exists.
    'public_tiers_enabled' => false,

    'intake' => [
        'throttle' => '6,1',
        'captcha' => [
            'provider' => env('COMMERCIAL_CAPTCHA', 'none'), // none | recaptcha | turnstile
            'site_key' => env('COMMERCIAL_CAPTCHA_SITE_KEY'),
            'secret' => env('COMMERCIAL_CAPTCHA_SECRET'),
        ],
        'disposable_domains' => [
            'mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'temp-mail.org', 'yopmail.com',
            'trashmail.com', 'getnada.com', 'sharklasers.com', 'dispostable.com', 'maildrop.cc', 'throwawaymail.com',
            'fakeinbox.com', 'mintemail.com', 'mohmal.com', 'emailondeck.com', 'spamgourmet.com', 'tempail.com',
        ],
        'staff_notify_emails' => array_filter(explode(',', (string) env('COMMERCIAL_STAFF_EMAILS', ''))),
        'website_message' => 'Request a tailored proposal. Tujitume pricing is based on your program size, workflow, application volume, verification requirements, integrations and AI usage. Start with a focused pilot or request pricing for a broader rollout.',
        'auto_reply' => 'Thank you for your interest in Tujitume. We prepare pricing around the actual program you intend to manage so that you pay for the capacity, workflows and support you need. We will first confirm your program scope, expected volume, review process, disbursement and verification requirements, integrations and anticipated AI usage. We will then provide a proposal covering implementation, the recurring subscription, included AI credits and options for additional prepaid credits or controlled pay-as-you-go usage.',
    ],

    'proposals' => [
        'valid_days' => 30,
        'number_prefix' => 'PRP',
    ],

    'invoices' => [
        'number_prefix' => 'INV',
        'due_days' => 14,
    ],

    'contracts' => [
        'review_after_days' => ['min' => 60, 'max' => 90, 'default' => 60],
        'discount_reminder_days' => [30, 14, 7],
    ],

    'continuation' => [
        'request_ttl_days' => 7,
        'payg_default_days' => 7,
    ],

    'mpesa' => [
        'callback_path' => '/lipr-callback/commercial',
        'stk_timeout_seconds' => 30,
    ],

    'metering_retry' => ['max_attempts' => 5],

    'pdf_url_minutes' => 10,
    'storage_disk' => env('COMMERCIAL_DISK', 's3'),

    // Status colours for commercial resources (same meaning as config/status.php).
    'status_colors' => [
        'lead' => ['new' => 'info', 'contacted' => 'info', 'discovery' => 'warning', 'scoping' => 'warning', 'costing' => 'warning',
            'proposal_draft' => 'warning', 'pending_approval' => 'warning', 'proposal_sent' => 'info', 'accepted' => 'success',
            'contracted' => 'success', 'launched' => 'success', 'pilot_review' => 'warning', 'renewal' => 'warning', 'lost' => 'neutral'],
        'proposal' => ['draft' => 'neutral', 'pending_approval' => 'warning', 'approved' => 'success', 'sent' => 'info',
            'accepted' => 'success', 'declined' => 'danger', 'expired' => 'neutral', 'superseded' => 'neutral', 'changes_requested' => 'warning', 'rejected' => 'danger'],
        'contract' => ['pending' => 'warning', 'active' => 'success', 'suspended' => 'danger', 'ended' => 'neutral', 'renewed' => 'neutral'],
        'invoice' => ['draft' => 'neutral', 'issued' => 'info', 'paid' => 'success', 'overdue' => 'danger', 'void' => 'neutral'],
        'payment' => ['pending' => 'warning', 'succeeded' => 'success', 'failed' => 'danger'],
        'continuation' => ['open' => 'warning', 'approved' => 'success', 'declined' => 'danger', 'expired' => 'neutral'],
        'allotment' => ['active' => 'success', 'expired' => 'neutral', 'used' => 'neutral', 'scheduled' => 'info'],
        'record' => ['draft' => 'neutral', 'pending_approval' => 'warning', 'active' => 'success', 'retired' => 'neutral', 'rejected' => 'danger'],
        'concession' => ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger', 'expired' => 'neutral'],
    ],
];
