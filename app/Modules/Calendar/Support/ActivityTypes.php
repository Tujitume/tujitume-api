<?php

namespace App\Modules\Calendar\Support;

/** What a round, or a session, is (guide section 4). An application form is today's round. */
final class ActivityTypes
{
    public const DEFAULT = 'application_form';

    public const ROUND = [
        'application_form', 'document_submission', 'assessment', 'physical_meeting', 'virtual_meeting', 'interview',
        'training', 'workshop', 'pitch_session', 'site_visit', 'group_exercise', 'mentorship_session', 'evaluation',
        'final_selection',
    ];

    /** A form or a document submission is answered online, not attended: every other type can have sessions */
    public const SESSION = [
        'assessment', 'physical_meeting', 'virtual_meeting', 'interview', 'training', 'workshop', 'pitch_session',
        'site_visit', 'group_exercise', 'mentorship_session', 'evaluation', 'final_selection',
    ];

    /** Types answered with the question engine only (no session) */
    public const FORM_ONLY = ['application_form', 'document_submission'];

    public static function forRound(?string $type): string
    {
        return in_array($type, self::ROUND, true) ? $type : self::DEFAULT;
    }

    public static function hasSessions(?string $type): bool
    {
        return in_array($type, self::SESSION, true);
    }
}
