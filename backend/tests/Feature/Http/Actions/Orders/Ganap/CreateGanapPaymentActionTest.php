<?php

namespace Tests\Feature\Http\Actions\Orders\Ganap;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\Models\Account;
use HiEvents\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CreateGanapPaymentActionTest extends TestCase
{
    use DatabaseTransactions;

    private const CHECKOUT_SECRET = 'checkout-secret-for-hmac';

    private const WEBHOOK_SECRET = 'webhook-secret-for-hmac';

    private int $organizerId;

    private int $eventId;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $account = Account::factory()->create();

        $this->organizerId = DB::table('organizers')->insertGetId([
            'account_id' => $account->id,
            'name' => 'Manila Events Co',
            'email' => 'manila-'.uniqid().'@example.com',
            'currency' => 'PHP',
            'timezone' => 'Asia/Manila',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->eventId = DB::table('events')->insertGetId([
            'title' => 'Ganap checkout test event',
            'short_id' => 'EVTGANAP',
            'organizer_id' => $this->organizerId,
            'account_id' => $account->id,
            'user_id' => $user->id,
            'currency' => 'PHP',
            'status' => 'LIVE',
            'start_date' => now()->addDay(),
            'end_date' => now()->addDay()->addHours(3),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->setProviders(['GANAP']);
    }

    private function setProviders(array $providers): void
    {
        DB::table('event_settings')->insert([
            'event_id' => $this->eventId,
            'payment_providers' => json_encode($providers),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function configureGanapAccount(): void
    {
        DB::table('organizer_ganap_accounts')->insert([
            'organizer_id' => $this->organizerId,
            'checkout_project_uuid' => '6f1c2f9e-0000-4a00-9000-abcdefabcdef',
            'checkout_secret' => Crypt::encryptString(self::CHECKOUT_SECRET),
            'webhook_secret' => Crypt::encryptString(self::WEBHOOK_SECRET),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{id: int, short_id: string, session_id: string}
     */
    private function makeReservedOrder(array $overrides = []): array
    {
        $sessionId = 'session-'.uniqid();

        $id = DB::table('orders')->insertGetId(array_merge([
            'event_id' => $this->eventId,
            'short_id' => 'ORD'.strtoupper(substr(uniqid(), -8)),
            'public_id' => (string) random_int(100000, 999999),
            'currency' => 'PHP',
            'status' => 'RESERVED',
            'payment_status' => 'AWAITING_PAYMENT',
            'payment_provider' => null,
            'total_gross' => 250.00,
            'total_before_additions' => 250.00,
            'total_refunded' => 0,
            'reserved_until' => now()->addMinutes(30),
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'email' => 'maria@example.com',
            'session_id' => $sessionId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return [
            'id' => $id,
            'short_id' => (string) DB::table('orders')->where('id', $id)->value('short_id'),
            'session_id' => $sessionId,
        ];
    }

    private function pay(array $order): TestResponse
    {
        return $this->postJson(sprintf(
            '/public/events/%d/order/%s/ganap/payment?session_identifier=%s',
            $this->eventId,
            $order['short_id'],
            $order['session_id'],
        ));
    }

    private function fakeCheckout(string $redirectUrl = 'https://ganap.net/pay/GANAP-REF-1'): void
    {
        Http::fake([
            'convex-top-api.ganap.net/*' => Http::response([
                'referenceNumber' => 'GANAP-REF-1',
                'redirectUrl' => $redirectUrl,
            ]),
        ]);
    }

    private function fakeTwoCheckouts(): void
    {
        Http::fakeSequence('convex-top-api.ganap.net/*')
            ->push(['referenceNumber' => 'GANAP-REF-1', 'redirectUrl' => 'https://ganap.net/pay/GANAP-REF-1'])
            ->push(['referenceNumber' => 'GANAP-REF-2', 'redirectUrl' => 'https://ganap.net/pay/GANAP-REF-2']);
    }

    private function postWebhook(string $body): TestResponse
    {
        return $this->call(
            method: 'POST',
            uri: sprintf('/public/webhooks/ganap/%d', $this->organizerId),
            parameters: [],
            cookies: [],
            files: [],
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_GANAP_EVENT' => 'transaction.paid',
                'HTTP_X_GANAP_SIGNATURE' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
            ],
            content: $body,
        );
    }

    /**
     * @return Collection<int, array{0: Request, 1: Response}>
     */
    private function recordedCheckouts(): Collection
    {
        return Http::recorded();
    }

    public function test_it_opens_a_ganap_checkout_and_records_the_payment(): void
    {
        $this->configureGanapAccount();
        $this->fakeCheckout();

        $order = $this->makeReservedOrder();

        $response = $this->pay($order);

        $response->assertStatus(200);
        $response->assertJsonPath('data.reference_number', 'GANAP-REF-1');
        $response->assertJsonPath('data.redirect_kind', 'url');
        $response->assertJsonPath('data.redirect_value', 'https://ganap.net/pay/GANAP-REF-1');
        $response->assertJsonPath('data.pay_url', null);

        $orderRow = DB::table('orders')->where('id', $order['id'])->first();
        $this->assertSame(PaymentProviders::GANAP->value, $orderRow->payment_provider);
        $this->assertSame('RESERVED', $orderRow->status);

        $payment = DB::table('ganap_payments')->where('order_id', $order['id'])->first();
        $this->assertSame('GANAP-REF-1', $payment->reference_number);
        $this->assertSame('PENDING', $payment->status);
        $this->assertSame(250.00, (float) $payment->amount);
    }

    public function test_a_repeat_call_reuses_the_existing_reference_instead_of_minting_another(): void
    {
        $this->configureGanapAccount();
        $this->fakeCheckout();

        $order = $this->makeReservedOrder();

        $this->pay($order)->assertStatus(200);
        $second = $this->pay($order);

        $second->assertStatus(200);
        $second->assertJsonPath('data.reference_number', 'GANAP-REF-1');

        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('ganap_payments')->where('order_id', $order['id'])->count());
    }

    public function test_a_retry_after_the_hold_opens_a_second_checkout_under_a_new_key(): void
    {
        $this->configureGanapAccount();
        $this->fakeTwoCheckouts();

        $order = $this->makeReservedOrder();

        $this->pay($order)->assertStatus(200)->assertJsonPath('data.reference_number', 'GANAP-REF-1');

        $this->travel(11)->minutes();

        $this->pay($order)->assertStatus(200)->assertJsonPath('data.reference_number', 'GANAP-REF-2');

        Http::assertSentCount(2);

        $keys = $this->recordedCheckouts()
            ->map(static fn (array $pair): mixed => $pair[0]->data()['idempotencyKey'] ?? null)
            ->all();
        $this->assertSame([$order['short_id'].'-1', $order['short_id'].'-2'], $keys);

        $references = DB::table('ganap_payments')
            ->where('order_id', $order['id'])
            ->orderBy('id')
            ->pluck('reference_number')
            ->all();
        $this->assertSame(['GANAP-REF-1', 'GANAP-REF-2'], $references);
        $this->assertSame('PENDING', DB::table('ganap_payments')->where('reference_number', 'GANAP-REF-1')->value('status'));
    }

    public function test_a_webhook_for_the_first_reference_still_settles_the_order_after_a_retry(): void
    {
        Bus::fake();
        $this->configureGanapAccount();
        $this->fakeTwoCheckouts();

        $order = $this->makeReservedOrder();

        $this->pay($order)->assertStatus(200);
        $this->travel(11)->minutes();
        $this->pay($order)->assertStatus(200);

        $body = json_encode([
            'event' => 'transaction.paid',
            'referenceNumber' => 'GANAP-REF-1',
            'externalReference' => $order['short_id'],
            'amount' => 250.00,
        ]);

        $this->postWebhook($body)->assertStatus(200);

        $this->assertSame('COMPLETED', DB::table('orders')->where('id', $order['id'])->value('status'));
        $this->assertSame('PAID', DB::table('ganap_payments')->where('reference_number', 'GANAP-REF-1')->value('status'));
        $this->assertSame('PENDING', DB::table('ganap_payments')->where('reference_number', 'GANAP-REF-2')->value('status'));
    }

    public function test_the_test_placeholder_is_returned_as_a_payload_with_a_pay_link(): void
    {
        $this->configureGanapAccount();
        $this->fakeCheckout('GANAP-TEST-DO-NOT-PAY:GANAP-REF-1');

        $order = $this->makeReservedOrder();

        $response = $this->pay($order);

        $response->assertStatus(200);
        $response->assertJsonPath('data.redirect_kind', 'qr_payload');
        $response->assertJsonPath('data.redirect_value', 'GANAP-TEST-DO-NOT-PAY:GANAP-REF-1');
        $response->assertJsonPath('data.pay_url', 'https://ganap.net/pay/GANAP-REF-1');
    }

    public function test_it_refuses_an_order_that_is_not_in_philippine_pesos(): void
    {
        $this->configureGanapAccount();
        Http::fake();

        $order = $this->makeReservedOrder(['currency' => 'USD']);

        $this->pay($order)->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('ganap_payments')->where('order_id', $order['id'])->count());
    }

    public function test_it_refuses_an_order_below_the_ganap_minimum(): void
    {
        $this->configureGanapAccount();
        Http::fake();

        $order = $this->makeReservedOrder(['total_gross' => 199.99, 'total_before_additions' => 199.99]);

        $this->pay($order)->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('ganap_payments')->where('order_id', $order['id'])->count());
    }

    public function test_it_refuses_when_the_organizer_has_not_configured_ganap(): void
    {
        Http::fake();

        $order = $this->makeReservedOrder();

        $this->pay($order)->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_it_refuses_when_the_event_does_not_offer_ganap(): void
    {
        $this->configureGanapAccount();
        Http::fake();

        DB::table('event_settings')->where('event_id', $this->eventId)->update([
            'payment_providers' => json_encode(['OFFLINE']),
        ]);

        $order = $this->makeReservedOrder();

        $this->pay($order)->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_a_ganap_error_is_surfaced_as_a_422(): void
    {
        $this->configureGanapAccount();

        Http::fake([
            'convex-top-api.ganap.net/*' => Http::response(['error' => 'project_not_found'], 401),
        ]);

        $order = $this->makeReservedOrder();

        $this->pay($order)->assertStatus(422);

        $this->assertSame(0, DB::table('ganap_payments')->where('order_id', $order['id'])->count());
    }
}
