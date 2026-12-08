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

    // One admin prepares, approves and sends everything: no second approver, and every platform admin has every commercial
    // permission. Set COMMERCIAL_SINGLE_ADMIN=false to bring back the four-eyes rule and the per-person permissions.
    'single_admin' => (bool) env('COMMERCIAL_SINGLE_ADMIN', true),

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

    // Accounts opened by the basic website form ("Start a Pilot" / "Request a Proposal")
    'requests' => [
        'link_days' => 14,       // how long the "set your password" link works
        'resend_minutes' => 10,  // the same link is not emailed again sooner than this
        'unclaimed_days' => 60,  // an account nobody ever opened is removed after this, freeing the email address
    ],

    // Starting estimates behind the auto-filled scope and calculator: hours, credits and dates, never prices (prices come from
    // the approved policy, staff rates and reference costs). Staff see every assumption and can change every value.
    'estimates' => [
        'roles' => ['implementation' => 'implementation', 'support' => 'support'],
        'implementation_hours' => ['base' => 16, 'per_program' => 4, 'max_programs' => 10, 'per_workflow' => 2, 'per_extra_round' => 2,
            'training' => 4, 'reporting' => 4, 'field_verification' => 4, 'migration_active' => 12, 'migration_history' => 24, 'varied_workflows_factor' => '1.5'],
        // 0 = built in: listed as included, never a separate price line
        'integration_hours' => ['crm' => 24, 'accounting' => 24, 'payments' => 16, 'identity' => 0, 'sso' => 24, 'bi' => 0, 'api' => 16, 'branding' => 0, 'mpesa' => 0, 'other' => 16],
        'support_hours' => ['base' => 2, 'account_manager' => 4, 'launch' => 2, 'extended' => 2, 'weekend' => 4],
        'scenario_factors' => ['high' => '1.5', 'exceptional' => '2'],
        'pilot_months' => 3,
        'contract_months' => 12,
        'start_in_days' => 14,
        'included_credits_step' => 10,
        'bundle_credits_step' => 50,
        'cap_step_minor' => 1000,
        'credit_validity_days' => 30,
        'documents_per_application' => 3,
        'concession_months' => 6,
    ],

    'proposals' => [
        'valid_days' => 30,
        'number_prefix' => 'PRP',
    ],

    'invoices' => [
        'number_prefix' => 'INV',
        'due_days' => 14,
    ],

    // From launch until the first invoice is paid: this share of the included credits, for these days (the first
    // invoice is due then). Paying it gives the rest of the period's credits; not paying pauses AI (enforcement on).
    'starter' => [
        'share_pct' => 25,
        'days' => 7,
    ],

    'contracts' => [
        'auto_create' => true, // the contract is prepared by itself when the customer accepts; staff only launch it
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
        // Real money only: the LIPR sandbox sends no prompt to the phone and approves by itself, so production refuses it.
        // Live payments need the live LIPR_BASE_PATH, LIPR_API_KEY, LIPR_API_SECRET, LIPR_SUBSCRIPTION_KEY in .env and the
        // live wallet in settings.platform_lipr_wallet.
        'allow_sandbox' => (bool) env('COMMERCIAL_MPESA_ALLOW_SANDBOX', env('APP_ENV', 'production') !== 'production'),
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
