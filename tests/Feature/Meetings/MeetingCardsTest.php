<?php

namespace Tests\Feature\Meetings;

use App\Models\Communication\Messages;

/** Meeting cards in a one-to-one chat: who can post them, what each reader sees, and today's chat with the switch off. */
class MeetingCardsTest extends MeetingsTestCase
{
    public function test_a_participant_shares_the_meeting_with_another_participant(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person(), $this->person()];
        $rows = $this->book($host, [$a, $b], ['title' => 'Call me on 0712 345 678']);
        $rowA = $rows->firstWhere('client_id', $a->id);

        $this->as($host)->postJson('/api/v1/meetings/'.$rowA->id.'/share', ['to_id' => $a->id])->assertCreated()
            ->assertJsonPath('data.type', 'meeting')->assertJsonPath('data.meeting_id', $rowA->id);
        $card = Messages::latest('id')->firstOrFail();
        $this->assertSame('meeting', $card->type);
        $this->assertSame($host->id, (int) $card->from_id);
        $this->assertStringStartsWith('Meeting: ', $card->msg);
        $this->assertStringNotContainsString('345', $card->msg); // the fallback text is masked like any message

        // An invitee may share with the host or another invitee; nobody outside the meeting, never to themselves
        $this->as($a)->postJson('/api/v1/meetings/'.$rowA->id.'/share', ['to_id' => $host->id])->assertCreated();
        $this->as($a)->postJson('/api/v1/meetings/'.$rowA->id.'/share', ['to_id' => $b->id])->assertCreated();
        $stranger = $this->person();
        $this->as($a)->postJson('/api/v1/meetings/'.$rowA->id.'/share', ['to_id' => $stranger->id])->assertStatus(422)->assertJsonPath('errors.code', 'not_participant');
        $this->as($a)->postJson('/api/v1/meetings/'.$rowA->id.'/share', ['to_id' => $a->id])->assertStatus(422);
        $this->as($stranger)->postJson('/api/v1/meetings/'.$rowA->id.'/share', ['to_id' => $host->id])->assertNotFound();

        // The chat's own route takes the same card
        $this->as($b)->postJson('/api/v1/messages', ['type' => 'meeting', 'meeting_id' => $rowA->id, 'to_id' => $host->id])->assertOk()->assertJsonPath('data.type', 'meeting');
        $this->as($stranger)->postJson('/api/v1/messages', ['type' => 'meeting', 'meeting_id' => $rowA->id, 'to_id' => $host->id])->assertNotFound();
        $this->as($b)->postJson('/api/v1/messages', ['type' => 'meeting', 'meeting_id' => 999999, 'to_id' => $host->id])->assertNotFound();

        // A cancelled meeting is not shared
        $this->service()->cancel($rowA, $host);
        $this->as($host)->postJson('/api/v1/meetings/'.$rowA->id.'/share', ['to_id' => $a->id])->assertStatus(422)->assertJsonPath('errors.code', 'cancelled');
    }

    public function test_the_card_shows_the_meeting_to_people_in_it_and_lets_the_invitee_answer(): void
    {
        $host = $this->person();
        $guest = $this->person();
        $rows = $this->book($host, [$guest], ['duration_minutes' => 60]);
        $this->as($host)->postJson('/api/v1/meetings/'.$rows->first()->id.'/share', ['to_id' => $guest->id])->assertCreated();

        $chat = collect($this->as($guest)->getJson('/api/v1/messages/thread/'.$host->id)->assertOk()->json('messages'));
        $card = $chat->firstWhere('type', 'meeting');
        $this->assertSame('Planning call', $card['meeting']['title']);
        $this->assertSame(60, $card['meeting']['duration_minutes']);
        $this->assertSame('https://meet.example.com/plan', $card['meeting']['link']);
        $this->assertSame($rows->first()->id, $card['meeting']['my_row_id']);
        $this->assertTrue($card['meeting']['can_respond']);
        $this->assertSame('pending', $card['meeting']['my_response']);

        // The invitee answers with today's respond route; the card shows it
        $this->as($guest)->postJson('/api/v1/respond-meeting', ['id' => $card['meeting']['my_row_id'], 'response' => 'accepted'])->assertOk();
        $inbox = collect($this->as($guest)->getJson('/api/v1/messages')->assertOk()->json('messages'));
        $this->assertSame('accepted', collect($inbox->first()['messages'])->firstWhere('type', 'meeting')['meeting']['my_response']);

        $hostCard = collect($this->as($host)->getJson('/api/v1/messages/thread/'.$guest->id)->json('messages'))->firstWhere('type', 'meeting');
        $this->assertTrue($hostCard['meeting']['is_host']);
        $this->assertNull($hostCard['meeting']['my_row_id']);
    }

    public function test_someone_outside_the_meeting_sees_only_the_fallback_text(): void
    {
        $host = $this->person();
        $guest = $this->person();
        $rows = $this->book($host, [$guest]);
        // A card written straight into the table to someone not in the meeting (it cannot be posted through the API)
        $outsider = $this->person();
        Messages::create(['msg' => 'Meeting: Planning call', 'to_id' => $outsider->id, 'from_id' => $host->id, 'type' => 'meeting', 'meeting_id' => $rows->first()->id]);

        $card = collect($this->as($outsider)->getJson('/api/v1/messages/thread/'.$host->id)->json('messages'))->first();
        $this->assertSame('Meeting: Planning call', $card['msg']);
        $this->assertNull($card['meeting']);
    }

    public function test_with_the_switch_off_the_chat_is_exactly_todays(): void
    {
        $host = $this->person();
        $guest = $this->person();
        $rows = $this->book($host, [$guest]);
        $this->as($host)->postJson('/api/v1/meetings/'.$rows->first()->id.'/share', ['to_id' => $guest->id])->assertCreated();
        $this->moduleOff('meetings');

        $messages = $this->as($guest)->getJson('/api/v1/messages/thread/'.$host->id)->assertOk()->json('messages');
        $this->assertArrayNotHasKey('type', $messages[0]);
        $this->assertArrayNotHasKey('meeting_id', $messages[0]);
        $this->assertArrayNotHasKey('meeting', $messages[0]);
        $this->assertSame('Meeting: Planning call', $messages[0]['msg']);

        // A card request is an ordinary message again (msg required, refused as today) and no card is made
        $before = Messages::count();
        $this->assertFalse($this->as($guest)->postJson('/api/v1/messages', ['type' => 'meeting', 'meeting_id' => $rows->first()->id, 'to_id' => $host->id])->isSuccessful());
        $this->assertSame($before, Messages::count());
        $this->as($guest)->postJson('/api/v1/messages', ['msg' => 'Hello', 'to_id' => $host->id])->assertOk()->assertExactJson(['message' => 'Message Sent!', 'text' => 'Hello']);
        $this->as($host)->postJson('/api/v1/meetings/'.$rows->first()->id.'/share', ['to_id' => $guest->id])->assertNotFound();
    }
}
