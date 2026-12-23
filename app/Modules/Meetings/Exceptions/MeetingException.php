<?php

namespace App\Modules\Meetings\Exceptions;

use App\Http\Resources\ApiResponseResource;
use Illuminate\Http\JsonResponse;

/**
 * A meeting rule said no. `$code` is a string the app can show:
 *   invalid_duration      the length is not 30, 60, 90 or 120 minutes
 *   outside_office_hours  the time is not inside the host's Office Hours (when asked)
 *   clash                 the host has another live meeting at that time
 *   in_past               the start is not in the future
 *   not_allowed           this person may not do this (403)
 *   invalid_place         in person without an address or map pin, or an unknown place
 *   invalid_linkable      an unknown linked record type, or the record does not exist
 *   cancelled             the meeting (or this row) is cancelled or declined
 *   too_early             attendance before the meeting started
 *   invalid_attendance    attendance other than attended or missed
 *   no_invitees           nobody other than the host to invite
 * Rendered as the common error envelope {success:false, message, errors:{code}}.
 */
class MeetingException extends \RuntimeException
{
    /** @var string the reason (PDOException-style string code) */
    public $code;

    public int $status;

    public function __construct(string $code, string $message = '', int $status = 0)
    {
        parent::__construct($message !== '' ? $message : self::messageFor($code));
        $this->code = $code;
        $this->status = $status ?: self::statusFor($code);
    }

    public function reason(): string
    {
        return (string) $this->code;
    }

    public static function statusFor(string $code): int
    {
        return match ($code) {
            'not_allowed' => 403,
            'not_found' => 404,
            default => 422,
        };
    }

    public static function messageFor(string $code): string
    {
        return match ($code) {
            'invalid_duration' => 'Choose a length of 30, 60, 90 or 120 minutes.',
            'outside_office_hours' => 'This time is outside the Office Hours.',
            'clash' => 'The host already has a meeting at this time. Choose another time.',
            'in_past' => 'Choose a time in the future.',
            'not_allowed' => 'You cannot do this for this meeting.',
            'invalid_place' => 'Add an address or a map pin for an in-person meeting.',
            'invalid_linkable' => 'The record this meeting is for was not found.',
            'cancelled' => 'This meeting is cancelled.',
            'too_early' => 'You can mark attendance once the meeting has started.',
            'invalid_attendance' => 'Mark the person as attended or missed.',
            'no_invitees' => 'Choose at least one person other than yourself to invite.',
            'not_found' => 'Meeting not found.',
            default => 'This meeting cannot be saved.',
        };
    }

    public function render(): JsonResponse
    {
        return ApiResponseResource::error($this->getMessage(), ['code' => $this->reason()], $this->status);
    }
}
