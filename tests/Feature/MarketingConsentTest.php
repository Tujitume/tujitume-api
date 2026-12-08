<?php

use App\Models\Misc\Prospects;
use App\Service\Account\ActionAcknowledgement;
use App\Service\Account\MarketingSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

it('does not subscribe through the legacy GET endpoint or without a separate opt-in', function () {
    $this->getJson('/api/v1/JitumeSubscribeEmail/jane@example.test')->assertStatus(410);
    $this->postJson('/api/v1/marketing/subscriptions', ['email' => 'jane@example.test'])
        ->assertStatus(422)->assertJsonValidationErrors('accept_marketing');
    expect(Prospects::count())->toBe(0);
});

it('records an optional marketing opt-in and lets the subscriber withdraw', function () {
    $token = app(MarketingSubscription::class)->recordOptIn('Jane@Example.Test', 'sw');
    $prospect = Prospects::query()->sole();
    expect($prospect->email)->toBe('jane@example.test')
        ->and($prospect->consent_at)->not->toBeNull()
        ->and($prospect->confirmed_at)->toBeNull()
        ->and($prospect->withdrawn_at)->toBeNull();
    $this->assertDatabaseHas('action_acknowledgements', [
        'action' => 'marketing_subscription',
        'subject_type' => 'marketing_prospect',
        'subject_id' => $prospect->id,
        'statement' => ActionAcknowledgement::MARKETING_STATEMENT_SW,
    ]);

    $this->get('/api/v1/marketing/confirm/'.$token)->assertOk();
    expect(Prospects::query()->firstOrFail()->confirmed_at)->toBeNull();
    $this->post('/api/v1/marketing/confirm/'.$token)->assertOk();
    expect(Prospects::query()->firstOrFail()->confirmed_at)->not->toBeNull();
    $this->get('/api/v1/marketing/unsubscribe/'.$token)->assertOk();
    expect(Prospects::query()->firstOrFail()->withdrawn_at)->toBeNull();
    $this->post('/api/v1/marketing/unsubscribe/'.$token)->assertOk();
    expect(Prospects::query()->firstOrFail()->withdrawn_at)->not->toBeNull();
    $this->post('/api/v1/marketing/unsubscribe/'.$token)->assertStatus(410);
    $this->assertDatabaseHas('action_acknowledgements', [
        'action' => 'marketing_withdrawal',
        'subject_type' => 'marketing_prospect',
        'subject_id' => $prospect->id,
    ]);
});
