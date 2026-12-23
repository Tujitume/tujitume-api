<?php

namespace Tests\Feature\Meetings;

use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Communication\Meeting;
use App\Models\Communication\Notifications;
use App\Models\Communication\Schedule;
use App\Modules\Meetings\Services\MeetingService;
use App\Modules\Meetings\Support\MeetingsModule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Access\AccessTestCase;

/**
 * The meetings module switched on (platform and the fixture organization). Time is fixed at Monday 2027-01-04
 * 08:00 UTC (11:00 in Nairobi) unless a test travels. Emails go to the array mailer (sentMails()).
 */
abstract class MeetingsTestCase extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2027-01-04 08:00:00', 'UTC'));
        MeetingsModule::forget();
        $this->moduleOn('meetings');
    }

    protected function service(): MeetingService
    {
        return app(MeetingService::class);
    }

    protected function person(string $zone = 'Africa/Nairobi', int $type = 1): User
    {
        $user = User::factory()->create(['user_type_id' => $type]);
        UserSetting::query()->updateOrCreate(['user_id' => $user->id], ['timezone' => $zone]);

        return $user->fresh();
    }

    /** Office Hours as create-schedule saves them (JSON lists, encoded twice by the array cast) */
    protected function officeHours(User $user, array $days, string $start = '09:00', string $end = '17:00', string $zone = 'Africa/Nairobi', ?string $link = null): void
    {
        Schedule::create([
            'user_id' => $user->id,
            'timezone' => $zone,
            'day' => json_encode($days),
            'start_hour' => json_encode(array_fill(0, count($days), $start)),
            'end_hour' => json_encode(array_fill(0, count($days), $end)),
        ] + ($link ? ['meeting_link' => $link] : []));
    }

    /** Books through the service: by default a 30-minute online meeting on Tuesday 2027-01-05 10:00 Nairobi time */
    protected function book(User $host, array $invitees, array $data = []): Collection
    {
        return $this->service()->book($data + [
            'host' => $host,
            'invitees' => $invitees,
            'booked_by' => $host,
            'date' => '2027-01-05',
            'time' => '10:00',
            'timezone' => 'Africa/Nairobi',
            'duration_minutes' => 30,
            'title' => 'Planning call',
            'place_type' => 'online',
            'link' => 'https://meet.example.com/plan',
        ]);
    }

    protected function noticesTo(User $user): Collection
    {
        return Notifications::where('receiver_id', $user->id)->orderBy('id')->pluck('text');
    }

    protected function sentMails()
    {
        return collect(Mail::getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage());
    }

    protected function mailsTo(string $email)
    {
        return $this->sentMails()->filter(fn ($m) => $m->getTo()[0]->getAddress() === $email)->values();
    }

    protected function row(int $id): Meeting
    {
        return Meeting::findOrFail($id);
    }
}
