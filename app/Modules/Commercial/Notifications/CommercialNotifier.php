<?php

namespace App\Modules\Commercial\Notifications;

use App\Models\Admin;
use App\Models\Auth\User;
use App\Modules\Commercial\Models\StaffPermission;
use App\Service\Misc\AutomatedAccounts;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;

/**
 * Commercial emails and bell notifications (D-010: module mailer on the existing EmailService + branded partials;
 * ProgramNotificationService::getEventConfig is not edited). Customer messages carry only customer-facing text —
 * never cost, factors, margins or provider data. Recipient guards match the platform's: generated test addresses,
 * ended-trial addresses (@trial.invalid) and placeholder/imported users (no password) receive nothing.
 */
class CommercialNotifier
{
    public const CUSTOMER_EVENTS = [
        'commercial.request_link', 'commercial.account_ready', 'commercial.lead_received', 'commercial.credit_alert', 'commercial.credits_exhausted', 'commercial.continuation_requested', 'commercial.continuation_decided',
        'commercial.bundle_purchased', 'commercial.invoice_issued', 'commercial.payment_received', 'commercial.pilot_discount_expiring',
        'commercial.proposal_ready', 'commercial.ai_paused_deadline', 'commercial.proposal_accepted_customer',
    ];

    public const INTERNAL_EVENTS = [
        'commercial.new_lead', 'commercial.proposal_pending_approval', 'commercial.proposal_decided', 'commercial.pilot_review_due',
        'commercial.metering_health', 'commercial.proposal_accepted', 'commercial.reconciliation_drift',
    ];

    /** @var array<int,array> sent messages (tests / health page) */
    public static array $sent = [];

    public function __construct(private EmailService $emailService = new EmailService())
    {
    }

    /** @param iterable<User|string> $recipients users or email addresses */
    public function customer(string $event, iterable $recipients, array $data = []): int
    {
        $config = $this->config($event, $data);
        $n = 0;
        foreach ($recipients as $r) {
            $email = $r instanceof User ? $r->email : (string) $r;
            if (! $this->deliverable($r, $email)) continue;
            if ($r instanceof User) {
                try {
                    app(NotificationService::class)->create($r->id, $r->id, $config['title'], $config['action_url'] ?? null, 'commercial');
                } catch (\Throwable $e) {
                    // The email still goes out when the bell fails
                }
            }
            $n += $this->mail($event, $email, $config, $r instanceof User ? ($r->first_name ?? $r->name ?? null) : null);
        }

        return $n;
    }

    public function internal(string $event, array $data = []): int
    {
        $config = $this->config($event, $data);
        $emails = collect(config('commercial.intake.staff_notify_emails', []));
        // One-admin mode: everyone who works in the console hears about everything, else the team's own address
        $single = (bool) config('commercial.single_admin');
        $managers = StaffPermission::when(! $single, fn ($q) => $q->whereIn('permission', $config['permissions'] ?? ['manage']))->pluck('admin_id');
        $emails = $emails->merge(Admin::whereIn('id', $managers)->pluck('email'))->filter()->unique();
        if ($single && $emails->isEmpty()) $emails = collect([(string) config('mail.tujitume.contact_email', 'info@tujitume.com')]);
        $n = 0;
        foreach ($emails as $email) {
            if (! $this->deliverable(null, $email)) continue;
            $n += $this->mail($event, $email, $config, null);
        }

        return $n;
    }

    private function mail(string $event, string $email, array $config, ?string $firstName): int
    {
        self::$sent[] = ['event' => $event, 'email' => $email, 'subject' => $config['subject'], 'lines' => $config['lines']];
        try {
            $ok = $this->emailService->send($config['subject'], 'commercial.notice', [
                // These come from Tujitume (the seller), not from the recipient's own organization
                'brand' => \App\Service\Notification\EmailBrand::defaults(),
                'email_title' => $config['title'], 'first_name' => $firstName, 'lines' => $config['lines'],
                'action_label' => $config['action_label'] ?? null, 'action_url' => $config['action_url'] ?? null,
            ], $email);

            return $ok ? 1 : 0;
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['area' => 'commercial.notify', 'event' => $event]);

            return 0;
        }
    }

    private function deliverable(mixed $recipient, ?string $email): bool
    {
        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        if (str_ends_with(strtolower($email), '@trial.invalid') || AutomatedAccounts::isEmail($email)) return false;
        if ($recipient instanceof User && $recipient->getAttribute('password') === null) return false; // placeholder / imported

        return true;
    }

    private function config(string $event, array $d): array
    {
        $front = rtrim((string) config('app.frontend_url'), '/');
        $billing = $front.'/dashboard/billing';
        $admin = \App\Support\AdminUrl::to('/admin/commercial');
        $v = fn ($k, $default = '') => e((string) ($d[$k] ?? $default));
        $form = ($d['source'] ?? '') === 'start_pilot' ? 'pilot request' : 'proposal request';
        $new = ! empty($d['new_account']);

        return match ($event) {
            'commercial.request_link' => [
                'subject' => $new ? 'Set your password to continue your '.$form : 'Continue your '.$form, 'title' => $new ? 'Your account is ready' : 'Continue your '.$form,
                'lines' => $new ? [
                    'Thank you for your interest in Tujitume. We opened an account for '.$v('org_name').' with your email address.',
                    'Choose a password and your '.$form.' opens. What you already told us is filled in, and you can save it and come back at any time.',
                    'This link is personal and works until '.$v('valid_until').'.',
                ] : ['Thank you for your interest in Tujitume. Sign in with '.$v('email').' and your '.$form.' opens. What we already know about your organization is filled in, and you can save it and come back at any time.'],
                'action_label' => $new ? 'Choose a password and continue' : 'Sign in and continue', 'action_url' => $d['url'] ?? $front],
            'commercial.account_ready' => [
                'subject' => 'Open your Tujitume account', 'title' => 'Your account is ready',
                'lines' => array_merge(['Thank you for accepting our proposal. '.$v('org_name').' has its own Tujitume account and workspace.'], $new
                    ? ['Choose a password to open it. Your plan is the one in the proposal you accepted, so there is no subscription to choose.', 'This link is personal and works until '.$v('valid_until').'.']
                    : ['Sign in with '.$v('email').' to open it. Your plan is the one in the proposal you accepted, so there is no subscription to choose.']),
                'action_label' => $new ? 'Choose a password' : 'Sign in', 'action_url' => $d['url'] ?? $front],
            'commercial.lead_received' => [
                'subject' => 'Thank you for your interest in Tujitume', 'title' => ($d['source'] ?? '') === 'start_pilot' ? 'Your pilot request' : 'Your proposal request',
                'lines' => [e((string) config('commercial.intake.auto_reply'))]],
            'commercial.credit_alert' => [
                'subject' => "You have used {$v('threshold')}% of your AI credits", 'title' => 'AI credit usage alert',
                'lines' => ["Your organization has used {$v('percent_used')}% of this period's AI credits ({$v('used')} of {$v('total')}).",
                    (int) ($d['threshold'] ?? 0) >= 100 ? 'AI actions may pause until more credits are added, depending on your settings.' : 'You can buy a prepaid bundle or review your controls in Billing & AI usage.'],
                'action_label' => 'Open Billing & AI usage', 'action_url' => $billing],
            'commercial.credits_exhausted' => [
                'subject' => 'Your AI credits are used up', 'title' => 'AI credits used up',
                'lines' => ['Your organization has used all available AI credits for this period.', $v('behaviour', 'AI actions are paused until credits are added.')],
                'action_label' => 'Add credits', 'action_url' => $billing],
            'commercial.continuation_requested' => [
                'subject' => 'Approval needed: continue AI usage', 'title' => 'Your approval is needed',
                'lines' => ['AI credits are used up, so AI actions are paused.', 'As account administrator you can approve a prepaid bundle or a limited pay-as-you-go continuation, or decline.'],
                'action_label' => 'Review the request', 'action_url' => $billing.'?tab=requests'],
            'commercial.continuation_decided' => [
                'subject' => 'AI usage request '.$v('decision'), 'title' => 'AI usage request '.$v('decision'),
                'lines' => [$v('summary', 'The request was decided.')], 'action_label' => 'Open Billing & AI usage', 'action_url' => $billing],
            'commercial.bundle_purchased' => [
                'subject' => 'Credits added: '.$v('credits').' credits', 'title' => 'Credits added',
                'lines' => [$v('credits').' prepaid credits were added to your organization'.(isset($d['expires']) ? ', valid until '.$v('expires') : '').'.'],
                'action_label' => 'View credits', 'action_url' => $billing.'?tab=credits'],
            'commercial.invoice_issued' => ! empty($d['trial']) && ! isset($d['pay_url']) ? [
                // The first invoice of a 7-day trial: the trial runs now, payment comes when it ends
                'subject' => 'Your '.$v('days', '7').'-day Tujitume trial has started', 'title' => 'Your trial has started',
                'lines' => array_merge(['Thank you for accepting our proposal. Your plan is ready and your '.$v('days', '7').'-day free trial starts today. During the trial you can use Tujitume with part of your AI credits.',
                    'After the trial, on '.$v('due_date_label', $d['due_date'] ?? '').', your first payment is due: invoice '.$v('number').' for '.$v('total').' ('.$v('total_kes').'). Pay it with M-Pesa from Billing & AI usage any time before then to keep your plan and get the rest of your AI credits.'],
                    // An account opened by a request is locked when the trial ends unpaid (owner, 2026-12-15)
                    ! empty($d['locks']) ? ['If it is not paid by then, your account is locked: you cannot use Tujitume until it is paid. You can pay from Billing & AI usage, or without signing in with the button below.'] : [],
                    ['Billing & AI usage shows how many days of your trial are left.']),
                'action_label' => ! empty($d['locks']) ? 'Pay the invoice' : 'Open Billing & AI usage', 'action_url' => ! empty($d['locks']) ? ($d['trial_pay_url'] ?? $billing) : $billing] : [
                'subject' => 'Invoice '.$v('number').' from Tujitume', 'title' => 'New invoice',
                'lines' => isset($d['pay_url'])
                    ? array_merge(['Invoice '.$v('number').' for '.$v('total').' ('.$v('total_kes').') is due on '.$v('due_date').'.', 'Pay it with M-Pesa from the link below; no sign-in is needed.'],
                        ! empty($d['opens_account']) ? ['Once it is paid we email you the link to open your full Tujitume account. Your plan is the one in the proposal you accepted.'] : [])
                    : ['Invoice '.$v('number').' for '.$v('total').' ('.$v('total_kes').') is due on '.$v('due_date').'.', 'You can pay it with M-Pesa in Billing & AI usage.'],
                'action_label' => isset($d['pay_url']) ? 'Pay the invoice' : 'View invoice', 'action_url' => $d['pay_url'] ?? $billing.'?tab=invoices'],
            'commercial.payment_received' => [
                'subject' => 'Payment received for '.$v('number'), 'title' => 'Payment received',
                'lines' => array_merge(['We received '.$v('amount').' for invoice '.$v('number').'. Thank you.'],
                    ! empty($d['opens_account']) ? ['Next, create your full Tujitume account from your invoice page: the button is at the bottom, and the details you already gave us are filled in for you. Your demo account is closed now.'] : []),
                'action_label' => ! empty($d['opens_account']) ? 'Open the invoice to create your account' : (isset($d['pay_url']) ? 'View the invoice' : 'View invoices'), 'action_url' => $d['pay_url'] ?? $billing.'?tab=invoices'],
            'commercial.pilot_discount_expiring' => [
                'subject' => 'Your pilot price ends on '.$v('expiry'), 'title' => 'Pilot price ending',
                'lines' => ['Your pilot subscription price of '.$v('pilot').' ends on '.$v('expiry').'.', 'From then on the normal price of '.$v('normal').' applies.'],
                'action_label' => 'Open Billing & AI usage', 'action_url' => $billing],
            'commercial.proposal_ready' => [
                'subject' => 'Your Tujitume proposal '.$v('number'), 'title' => 'Your proposal is ready',
                'lines' => ['Thank you for your time. Your tailored proposal covers implementation, the subscription, included AI credits and options for additional usage.', 'It is valid until '.$v('valid_until').'.'],
                'action_label' => 'View the proposal', 'action_url' => $d['url'] ?? $front],
            'commercial.ai_paused_deadline' => [
                'subject' => 'AI review paused in '.$v('round_name'), 'title' => 'AI review paused: credits exhausted',
                'lines' => ['AI review in '.$v('round_name').' is paused because AI credits are used up. The review period ends on '.$v('review_end').'.', 'Applications are waiting, not failed: they continue automatically when credits are added.'],
                'action_label' => 'Add credits', 'action_url' => $billing],
            'commercial.new_lead' => ['permissions' => ['manage'],
                'subject' => (! empty($d['updated']) ? 'Request changed: ' : 'New request to price: ').$v('org_name').' ('.$v('source').')',
                'title' => ! empty($d['updated']) ? 'The customer changed their request' : 'New request to price',
                'lines' => [$v('org_name').' — '.$v('contact_name').' ('.$v('contact_email').')', 'Reference '.$v('reference').'. The scope and the prices are already filled in: check them and send the proposal.'],
                'action_label' => 'Open request', 'action_url' => $admin.'#/leads/'.$v('id')],
            'commercial.proposal_pending_approval' => ['permissions' => ['approve'],
                'subject' => 'Proposal awaiting approval: '.$v('number'), 'title' => 'Proposal awaiting approval',
                'lines' => ['Proposal '.$v('number').' v'.$v('version').' for '.$v('org_name').' needs a decision.', $v('violations', '0').' guardrail item(s) need review.'],
                'action_label' => 'Open approvals', 'action_url' => $admin.'#/approvals'],
            'commercial.proposal_decided' => [
                'subject' => 'Proposal '.$v('number').' '.$v('decision'), 'title' => 'Proposal '.$v('decision'),
                'lines' => [$v('comment', '—')], 'action_label' => 'Open proposal', 'action_url' => $admin.'#/proposals/'.$v('id')],
            'commercial.proposal_accepted_customer' => [
                'subject' => 'Thank you for accepting proposal '.$v('number'), 'title' => 'Thank you for accepting',
                'lines' => ! empty($d['trial'])
                    ? ['Thank you for accepting proposal '.$v('number').'. We are setting up your plan and will email you when it is ready.', 'Your '.$v('days', '7').'-day free trial starts on that day. Your first payment is due when the trial ends.']
                    : ['Thank you for accepting proposal '.$v('number').'. We are setting up your plan and will email you your first invoice when it is ready.', 'Your plan starts once that invoice is paid.']],
            'commercial.proposal_accepted' => [
                'subject' => 'Proposal accepted: '.$v('number'), 'title' => 'Proposal accepted',
                'lines' => [$v('name').' accepted proposal '.$v('number').' for '.$v('org_name').'. '.(! empty($d['trial_started'])
                    ? 'They chose the 7-day trial and already use their Tujitume account, so the contract was launched by itself: their trial runs and their first invoice is due when it ends. Nothing to do.'
                    : (! empty($d['contract_id']) ? 'The contract is prepared: check it and press Launch.' : 'Create the contract and complete the launch checklist.').' '.$v('sign_up'))],
                'action_label' => ! empty($d['contract_id']) ? 'Open contract' : 'Open proposal', 'action_url' => $admin.(! empty($d['contract_id']) ? '#/contracts/'.$v('contract_id') : '#/proposals/'.$v('id'))],
            'commercial.pilot_review_due' => [
                'subject' => 'Pilot review due: '.$v('org_name'), 'title' => 'Pilot review due',
                'lines' => ['The pilot review for '.$v('org_name').' is due on '.$v('due_at').'. The review report is ready in the console.'],
                'action_label' => 'Open pilot review', 'action_url' => $admin.'#/contracts/'.$v('contract_id')],
            'commercial.metering_health' => ['permissions' => ['manage', 'finance'],
                'subject' => 'Metering needs attention', 'title' => 'Metering health',
                'lines' => [$v('summary')], 'action_label' => 'Open metering health', 'action_url' => $admin.'#/health'],
            'commercial.reconciliation_drift' => ['permissions' => ['finance'],
                'subject' => 'Credit ledger drift detected', 'title' => 'Ledger reconciliation',
                'lines' => [$v('summary')], 'action_label' => 'Open metering health', 'action_url' => $admin.'#/health'],
            default => throw new \InvalidArgumentException("Unknown commercial event {$event}"),
        };
    }
}
