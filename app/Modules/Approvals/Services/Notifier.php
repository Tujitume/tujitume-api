<?php

namespace App\Modules\Approvals\Services;

use App\Models\Auth\User;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalRequestStep;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;

/**
 * The approval notices: in the app (with its live push) and by email. Approvers hear when a decision is waiting for
 * them (asked, reminded, overdue, escalated); the submitter hears every outcome. A notice never fails the request.
 */
final class Notifier
{
    public const INBOX = 'dashboard.programOrg.approvals';
    public const DETAIL = 'dashboard.programOrg.approvalRequest';
    public const TYPE = 'approval';

    public static function detailLink(ApprovalRequest $request): string
    {
        return self::DETAIL.'::id='.$request->id;
    }

    /** A decision is waiting for these people */
    public static function asked(ApprovalRequest $request, ApprovalRequestStep $step, array $userIds, string $why = 'asked'): void
    {
        $by = self::name($request->submitter);
        $label = (string) $request->label;
        [$text, $subject, $line] = match ($why) {
            'reminder' => ["Reminder: “{$label}” is waiting for your approval ({$step->name}).", 'Reminder: approval waiting', "“{$label}” is still waiting for your decision at the step {$step->name}."],
            'overdue' => ["Overdue: “{$label}” passed its deadline at {$step->name}.", 'Approval overdue', "The decision on “{$label}” at the step {$step->name} is past its deadline."],
            'escalated' => ["Escalated to you: “{$label}” needs a decision ({$step->name}).", 'Approval escalated to you', "Nobody decided “{$label}” at the step {$step->name} in time, so it was escalated to you."],
            'reassigned' => ["“{$label}” was passed to you for approval ({$step->name}).", 'Approval passed to you', "The decision on “{$label}” at the step {$step->name} was passed to you."],
            default => ["{$by} sent “{$label}” for your approval ({$step->name}).", 'Approval needed', "{$by} sent “{$label}” for your approval. Your step: {$step->name}."],
        };
        if ($step->due_at && $why !== 'overdue') {
            $line .= ' Please decide by '.$step->due_at->format('d M Y H:i').' (UTC).';
        }
        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            self::tell($userId, (int) $request->submitted_by, $text, self::INBOX);
            self::mail($userId, $subject.': '.$label, [$line]);
        }
    }

    /** The submitter (and, for a void or cancel, the approvers who were waiting) hear the outcome */
    public static function outcome(ApprovalRequest $request, string $outcome, ?User $by = null, ?string $comment = null, array $alsoTell = []): void
    {
        $label = (string) $request->label;
        $who = $by ? self::name($by) : 'Tujitume';
        $text = match ($outcome) {
            'approved' => "“{$label}” was approved.",
            'completed' => "“{$label}” was approved and done.",
            'rejected' => "{$who} rejected “{$label}”.",
            'returned' => "{$who} sent “{$label}” back to you for changes.",
            'voided' => "The approval of “{$label}” is void because the record changed. Submit it again.",
            'cancelled' => "“{$label}” was withdrawn by {$who}; no decision is needed.",
            'action_failed' => "“{$label}” was approved, but it could not be completed: ".(string) $request->action_error,
            default => "“{$label}”: {$outcome}.",
        };
        if ($comment !== null && $comment !== '' && in_array($outcome, ['rejected', 'returned'], true)) {
            $text .= ' Comment: '.\Illuminate\Support\Str::limit($comment, 300);
        }
        $recipients = $outcome === 'cancelled' ? $alsoTell : array_merge([(int) $request->submitted_by], $alsoTell);
        foreach (array_unique(array_filter(array_map('intval', $recipients))) as $userId) {
            if ($by && $userId === (int) $by->id) {
                continue;
            }
            self::tell($userId, $by?->id, $text, self::detailLink($request));
            if ($userId === (int) $request->submitted_by && in_array($outcome, ['completed', 'rejected', 'returned', 'voided', 'action_failed'], true)) {
                self::mail($userId, 'Approval update: '.$label, [$text]);
            }
        }
    }

    private static function tell(int $toUserId, ?int $fromUserId, string $text, string $link): void
    {
        try {
            (new NotificationService())->create($toUserId, $fromUserId ?: 0, $text, $link, self::TYPE);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['approvals_notice' => $link]);
        }
    }

    private static function mail(int $userId, string $subject, array $lines): void
    {
        try {
            $user = User::find($userId);
            if ($user && filled($user->email)) {
                app(EmailService::class)->send($subject, 'approvals.notice', [
                    'title' => $subject, 'name' => self::name($user), 'lines' => $lines,
                ], $user->email);
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['approvals_mail' => $subject]);
        }
    }

    public static function name(?User $user): string
    {
        if (! $user) {
            return 'Someone';
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
