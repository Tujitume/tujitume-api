<?php

namespace Tests\Feature\DemoRequests;

use App\Models\Auth\User;
use App\Models\DemoRequest;
use App\Models\Finance\LiprPayment;
use App\Models\Misc\Setting;
use App\Models\Organizations\Organization;
use App\Service\Balance\RetrieveBalanceService;
use App\Service\Demo\DemoMoney;
use App\Service\DemoRequests\TrialAccountService;
use App\Service\LiprMpesa\LiprAuthService;
use App\Service\LiprMpesa\LiprPaymentService;
use App\Service\LiprMpesa\LiprW2W;
use App\Service\Program\OrganizationWalletLipr;
use Database\Seeders\ProgramIndustrySeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Demo accounts run on test money (owner, 2026-12-07: "in demo they are gods", and that money "should never ever be
 * mixed with real"). Demo wallets live only in our database; no demo call ever reaches LIPR or Stripe, and money
 * never crosses between demo and real wallets.
 */
class DemoMoneyTest extends TestCase
{
    use RefreshDatabase;

    private const REAL_WALLET = 'tujitume-real-123';
    private const PLATFORM = 'tujitume-platform';
    // What funded() leaves in each wallet: KSh 5,000,000 deposited into the organization wallet, 1,000,000 moved to My Wallet
    private const PERSONAL = 1000000.0;
    private const ORGANIZATION = 4000000.0;

    protected function setUp(): void
    {
        parent::setUp();
        DemoMoney::reset();
        $this->seed([RoleSeeder::class, ProgramIndustrySeeder::class]);
        Setting::updateOrCreate(['key' => 'platform_lipr_wallet'], ['value' => self::PLATFORM]);
        config(['services.lipr.base_path' => 'https://api.sandbox.lipr.io']);
        // Any request that would leave the server fails the test
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DemoMoney::reset();
        parent::tearDown();
    }

    private function demo(): array
    {
        $request = DemoRequest::create([
            'name' => 'Demo Owner', 'org' => 'Acme Housing', 'email' => 'owner@acme.test',
            'request_type' => DemoRequest::TYPE_DEMO, 'status' => DemoRequest::STATUS_PENDING,
        ]);
        app(TrialAccountService::class)->create($request);
        $request->refresh();

        return [User::findOrFail($request->trial_user_id), Organization::findOrFail($request->trial_organization_id), $request];
    }

    /** A demo that did what a person would: set up both wallets, deposited test money by M-Pesa and moved some to My Wallet. */
    private function funded(): array
    {
        [$owner, $org, $request] = $this->demo();
        $this->actingAs($owner);
        DemoMoney::openForOrganization($org);
        DemoMoney::openForUser($owner);
        $owner->refresh();
        $org->refresh();
        $this->assertTrue(app(OrganizationWalletLipr::class)->stkDeposit($org, 5000000, '254700000000')['success']);
        $this->assertTrue((new LiprW2W())->send(1000000, $owner->lipr_wallet, $org->lipr_wallet, 'To My Wallet')['success']);
        DemoMoney::flushCallbacks();

        return [$owner, $org, $request];
    }

    private function realUser(): User
    {
        $user = User::create(['first_name' => 'Real', 'last_name' => 'Person', 'email' => 'real@acme.test', 'password' => 'Secret123', 'user_type_id' => 3]);
        $user->forceFill(['lipr_wallet' => self::REAL_WALLET])->save();

        return $user;
    }

    public function test_a_new_demo_starts_with_no_wallet_and_no_money_and_sets_them_up_itself(): void
    {
        [$owner, $org] = $this->demo();

        $this->assertNull($owner->lipr_wallet);
        $this->assertNull($org->lipr_wallet);
        // Only the made-up service provider has one (paid in test money for its sample services)
        $this->assertSame(0, DB::table('demo_wallets')->whereIn('account', array_filter([$owner->lipr_wallet, $org->lipr_wallet]))->count());
        $this->assertSame(0.0, (float) DB::table('demo_wallets')->sum('balance'));

        $this->actingAs($owner)->postJson('/api/v1/lipr-onboard')->assertOk();
        $this->actingAs($owner)->postJson('/api/v1/programs/organization-wallet/setup')->assertOk();

        $owner->refresh();
        $org->refresh();
        $this->assertStringStartsWith('demo-', $owner->lipr_wallet);
        $this->assertStringStartsWith('demo-', $org->lipr_wallet);
        $this->assertSame(0.0, DemoMoney::balance($owner->lipr_wallet));
        $this->assertSame(0.0, DemoMoney::balance($org->lipr_wallet));
        Http::assertNothingSent();
    }

    public function test_test_money_is_never_given_to_a_real_organization_or_person(): void
    {
        $real = $this->realUser();
        $org = Organization::create(['name' => 'Real Org', 'owner_user_id' => $real->id, 'is_trial' => false]);

        try {
            DemoMoney::openForOrganization($org);
            $this->fail('A real organization got a demo wallet.');
        } catch (\App\Service\Demo\DemoMoneyRefused) {
        }
        $this->expectException(\App\Service\Demo\DemoMoneyRefused::class);
        DemoMoney::openForUser($real);
    }

    public function test_a_demo_reads_its_balance_and_gets_no_lipr_token_without_any_request_leaving(): void
    {
        [$owner] = $this->funded();

        $this->assertSame(DemoMoney::DUMMY_TOKEN, (new LiprAuthService())->authorize());
        $wallet = app(RetrieveBalanceService::class)->lipr($owner->id);
        $this->assertTrue($wallet['success']);
        $this->assertSame(self::PERSONAL, $wallet['data']['availableBalance']);
        Http::assertNothingSent();
    }

    public function test_test_money_moves_between_demo_wallets(): void
    {
        [$owner, $org] = $this->funded();

        $result = (new LiprW2W())->send(250000, $owner->lipr_wallet, $org->lipr_wallet, 'Top up');

        $this->assertTrue($result['success']);
        $this->assertSame(self::ORGANIZATION - 250000.0, DemoMoney::balance($org->lipr_wallet));
        $this->assertSame(self::PERSONAL + 250000.0, DemoMoney::balance($owner->lipr_wallet));
    }

    public function test_test_money_can_never_reach_a_real_wallet(): void
    {
        [$owner] = $this->funded();
        $this->realUser();
        $this->actingAs($owner);

        $result = (new LiprW2W())->send(1000, self::REAL_WALLET, $owner->lipr_wallet, 'Try to cash out');

        $this->assertFalse($result['success']);
        $this->assertSame(self::PERSONAL, DemoMoney::balance($owner->lipr_wallet));
        Http::assertNothingSent();
    }

    public function test_real_money_can_never_be_sent_to_a_demo_wallet(): void
    {
        [$owner] = $this->funded();
        $real = $this->realUser();
        $this->actingAs($real); // a real account, not the demo

        $w2w = (new LiprW2W())->send(1000, $owner->lipr_wallet, self::REAL_WALLET, 'Real to demo');
        $toWallet = app(LiprPaymentService::class)->toLiprWallet(self::REAL_WALLET, $owner->lipr_wallet, 1000, 1);
        $fromPlatform = (new LiprW2W())->send(1000, $owner->lipr_wallet, self::PLATFORM, 'Platform to demo outside a demo');

        $this->assertFalse($w2w['success']);
        $this->assertFalse(app(LiprPaymentService::class)->isSuccess($toWallet));
        $this->assertFalse($fromPlatform['success']);
        $this->assertSame(self::PERSONAL, DemoMoney::balance($owner->lipr_wallet));
        Http::assertNothingSent();
    }

    public function test_a_demo_can_never_move_real_money(): void
    {
        [$owner] = $this->funded();
        $this->realUser();
        $this->actingAs($owner);

        $payout = app(LiprPaymentService::class)->toMobile(self::REAL_WALLET, '254700000000', 500);
        $transfer = (new LiprW2W())->send(500, self::PLATFORM, self::REAL_WALLET, 'Real to platform from a demo');

        $this->assertFalse(app(LiprPaymentService::class)->isSuccess($payout));
        $this->assertFalse($transfer['success']);
        Http::assertNothingSent();
    }

    public function test_a_demo_payout_only_lowers_its_test_balance(): void
    {
        [$owner] = $this->funded();
        $this->actingAs($owner);

        $payout = app(LiprPaymentService::class)->toMobile($owner->lipr_wallet, '254700000000', 40000);
        $tooMuch = app(LiprPaymentService::class)->toMobile($owner->lipr_wallet, '254700000000', 5000000);

        $this->assertTrue(app(LiprPaymentService::class)->isSuccess($payout));
        $this->assertFalse(app(LiprPaymentService::class)->isSuccess($tooMuch));
        $this->assertSame(self::PERSONAL - 40000.0, DemoMoney::balance($owner->lipr_wallet));
        Http::assertNothingSent();
    }

    public function test_an_mpesa_deposit_into_a_demo_wallet_asks_no_phone_and_reports_back_like_lipr(): void
    {
        [$owner, $org] = $this->funded();

        $stk = app(OrganizationWalletLipr::class)->stkDeposit($org, 7500, '254700000000');
        $this->assertTrue($stk['success']);
        $this->assertSame(self::ORGANIZATION + 7500.0, DemoMoney::balance($org->lipr_wallet));

        // The simulated result arrives on the app's own signed callback, as LIPR's would
        DemoMoney::flushCallbacks();
        $payment = LiprPayment::where('reference_id', $stk['reference'])->first();
        $this->assertNotNull($payment);
        $this->assertSame('successful', strtolower((string) $payment->status));
        Http::assertNothingSent();
    }

    public function test_stripe_cannot_be_reached_while_a_demo_is_acting(): void
    {
        $this->expectException(\Stripe\Exception\ApiConnectionException::class);
        DemoMoney::run(fn () => (new \Stripe\StripeClient('sk_test_x'))->balance->retrieve());
    }

    public function test_real_payments_are_untouched(): void
    {
        $this->realUser();
        $this->actingAs(User::where('email', 'real@acme.test')->first());

        $this->assertNull(DemoMoney::intercept('POST', 'https://api.sandbox.lipr.io/partners/v1/wallets/transfer', [
            'fromWallet' => self::PLATFORM, 'toWallet' => self::REAL_WALLET, 'amount' => 10,
        ]));
        $this->assertSame('https://api.sandbox.lipr.io', config('services.lipr.base_path'));
    }

    public function test_ending_the_demo_deletes_its_wallets(): void
    {
        [, $org, $request] = $this->funded();

        app(TrialAccountService::class)->purge($request, DemoRequest::STATUS_EXPIRED);

        $this->assertSame(0, DB::table('demo_wallets')->where('organization_id', $org->id)->count());
        $this->assertSame(0, DB::table('demo_wallet_entries')->count());
    }
}
