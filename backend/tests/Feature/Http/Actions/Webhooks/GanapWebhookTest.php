<?php

namespace Tests\Feature\Http\Actions\Webhooks;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\Events\OrderStatusChangedEvent;
use HiEvents\Models\Account;
use HiEvents\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Mockery;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class GanapWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private const WEBHOOK_SECRET = 'organizer-webhook-secret';

    private const REFERENCE = 'GANAP-REF-WEBHOOK-1';

    private int $organizerId;

    private int $eventId;

    private int $completions = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();

        Event::listen(OrderStatusChangedEvent::class, function (): void {
            $this->completions++;
        });

        $user = User::factory()->create();
        $account = Account::factory()->create();

        $this->organizerId = $this->makeOrganizer($account->id);
        $this->eventId = $this->makeEvent($this->organizerId, $account->id, $user->id);

        DB::table('event_settings')->insert([
            'event_id' => $this->eventId,
            'payment_providers' => json_encode(['GANAP']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('organizer_ganap_accounts')->insert([
            'organizer_id' => $this->organizerId,
            'checkout_project_uuid' => '6f1c2f9e-0000-4a00-9000-abcdefabcdef',
            'checkout_secret' => Crypt::encryptString('checkout-secret'),
            'webhook_secret' => Crypt::encryptString(self::WEBHOOK_SECRET),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeOrganizer(int $accountId, string $name = 'Manila Events Co'): int
    {
        return DB::table('organizers')->insertGetId([
            'account_id' => $accountId,
            'name' => $name,
            'email' => 'manila-'.uniqid().'@example.com',
            'currency' => 'PHP',
            'timezone' => 'Asia/Manila',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeEvent(int $organizerId, int $accountId, int $userId): int
    {
        return DB::table('events')->insertGetId([
            'title' => 'Ganap webhook test event',
            'short_id' => 'EVT'.strtoupper(substr(uniqid(), -8)),
            'organizer_id' => $organizerId,
            'account_id' => $accountId,
            'user_id' => $userId,
            'currency' => 'PHP',
            'status' => 'LIVE',
            'start_date' => now()->addDay(),
            'end_date' => now()->addDay()->addHours(3),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array{id: int, short_id: string}
     */
    private function makePendingOrderAndPayment(
        float $amount = 250.00,
        ?int $organizerId = null,
        ?int $eventId = null,
        string $reference = self::REFERENCE,
    ): array {
        $organizerId ??= $this->organizerId;
        $eventId ??= $this->eventId;

        $orderId = DB::table('orders')->insertGetId([
            'event_id' => $eventId,
            'short_id' => 'ORD'.strtoupper(substr(uniqid(), -8)),
            'public_id' => (string) random_int(100000, 999999),
            'currency' => 'PHP',
            'status' => 'RESERVED',
            'payment_status' => 'AWAITING_PAYMENT',
            'payment_provider' => PaymentProviders::GANAP->value,
            'total_gross' => $amount,
            'total_before_additions' => $amount,
            'total_refunded' => 0,
            'reserved_until' => now()->addMinutes(30),
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'email' => 'maria@example.com',
            'session_id' => 'session-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $shortId = (string) DB::table('orders')->where('id', $orderId)->value('short_id');

        DB::table('ganap_payments')->insert([
            'order_id' => $orderId,
            'organizer_id' => $organizerId,
            'reference_number' => $reference,
            'amount' => $amount,
            'status' => 'PENDING',
            'redirect_kind' => 'url',
            'redirect_value' => 'https://ganap.net/pay/'.$reference,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['id' => $orderId, 'short_id' => $shortId];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function paidPayload(array $overrides = []): string
    {
        return json_encode(array_merge([
            'event' => 'transaction.paid',
            'referenceNumber' => self::REFERENCE,
            'externalReference' => 'ORDABC123',
            'amount' => 250.00,
            'currency' => 'PHP',
            'status' => 'paid',
            'customer' => ['name' => 'Maria Santos', 'email' => 'maria@example.com'],
            'metadata' => ['order_id' => 1, 'event_id' => $this->eventId],
            'timestamp' => now()->toIso8601String(),
        ], $overrides));
    }

    private function postWebhook(string $body, ?string $signature = null, ?int $organizerId = null): TestResponse
    {
        return $this->call(
            method: 'POST',
            uri: sprintf('/public/webhooks/ganap/%d', $organizerId ?? $this->organizerId),
            parameters: [],
            cookies: [],
            files: [],
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_GANAP_EVENT' => 'transaction.paid',
                'HTTP_X_GANAP_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
            ],
            content: $body,
        );
    }

    private function orderRow(array $order): object
    {
        return DB::table('orders')->where('id', $order['id'])->first();
    }

    private function paymentRow(string $reference = self::REFERENCE): object
    {
        return DB::table('ganap_payments')->where('reference_number', $reference)->first();
    }

    public function test_a_delivery_with_a_bad_signature_is_rejected(): void
    {
        $order = $this->makePendingOrderAndPayment();

        $this->postWebhook($this->paidPayload(), 'not-a-real-signature')->assertStatus(401);

        $this->assertSame('RESERVED', $this->orderRow($order)->status);
        $this->assertSame('PENDING', $this->paymentRow()->status);
    }

    public function test_a_delivery_for_an_unknown_organizer_is_rejected(): void
    {
        $this->makePendingOrderAndPayment();

        $this->postWebhook($this->paidPayload(), organizerId: $this->organizerId + 9999)->assertStatus(401);
    }

    public function test_a_delivery_signed_by_one_organizer_cannot_settle_another_organizers_payment(): void
    {
        $victimOrganizerId = $this->makeOrganizer(Account::factory()->create()->id, 'Cebu Events Co');
        $victimEventId = $this->makeEvent($victimOrganizerId, Account::factory()->create()->id, User::factory()->create()->id);
        $victimOrder = $this->makePendingOrderAndPayment(
            organizerId: $victimOrganizerId,
            eventId: $victimEventId,
            reference: 'GANAP-REF-VICTIM',
        );

        $body = $this->paidPayload([
            'referenceNumber' => 'GANAP-REF-VICTIM',
            'externalReference' => $victimOrder['short_id'],
        ]);

        $this->postWebhook($body, organizerId: $this->organizerId)->assertStatus(200);

        $order = $this->orderRow($victimOrder);
        $this->assertSame('RESERVED', $order->status);
        $this->assertSame('AWAITING_PAYMENT', $order->payment_status);

        $payment = $this->paymentRow('GANAP-REF-VICTIM');
        $this->assertSame('PENDING', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame(0, $this->completions);
    }

    public function test_a_signed_paid_delivery_completes_the_order(): void
    {
        $order = $this->makePendingOrderAndPayment();

        $this->postWebhook($this->paidPayload())->assertStatus(200);

        $row = $this->orderRow($order);
        $this->assertSame('COMPLETED', $row->status);
        $this->assertSame('PAYMENT_RECEIVED', $row->payment_status);
        $this->assertSame(PaymentProviders::GANAP->value, $row->payment_provider);

        $payment = $this->paymentRow();
        $this->assertSame('PAID', $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertNotNull($payment->last_webhook_payload);

        $this->assertSame(1, $this->completions);
    }

    public function test_the_same_delivery_twice_completes_the_order_once(): void
    {
        $order = $this->makePendingOrderAndPayment();

        $this->postWebhook($this->paidPayload())->assertStatus(200);
        $this->postWebhook($this->paidPayload())->assertStatus(200);

        $this->assertSame('COMPLETED', $this->orderRow($order)->status);
        $this->assertSame(1, DB::table('ganap_payments')->where('reference_number', self::REFERENCE)->count());
        $this->assertSame(1, $this->completions, 'A redelivered webhook must not complete the order twice.');
    }

    public function test_a_second_reference_paid_for_an_already_completed_order_is_logged_as_a_double_payment(): void
    {
        $logger = Mockery::spy(LoggerInterface::class);
        $this->app->instance(LoggerInterface::class, $logger);

        $order = $this->makePendingOrderAndPayment();

        $this->postWebhook($this->paidPayload())->assertStatus(200);

        DB::table('ganap_payments')->insert([
            'order_id' => $order['id'],
            'organizer_id' => $this->organizerId,
            'reference_number' => 'GANAP-REF-SECOND',
            'amount' => 250.00,
            'status' => 'PENDING',
            'redirect_kind' => 'url',
            'redirect_value' => 'https://ganap.net/pay/GANAP-REF-SECOND',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postWebhook($this->paidPayload(['referenceNumber' => 'GANAP-REF-SECOND']))->assertStatus(200);

        $this->assertSame('COMPLETED', $this->orderRow($order)->status);
        $this->assertSame(1, $this->completions, 'A second payment must not complete the order twice.');
        $this->assertSame('PENDING', $this->paymentRow('GANAP-REF-SECOND')->status);

        $logger->shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []): bool {
            return $message === 'Ganap was paid twice for an already completed order'
                && $context['settled_reference_number'] === self::REFERENCE
                && $context['reference_number'] === 'GANAP-REF-SECOND'
                && $context['amount'] === 250.0;
        })->once();
    }

    public function test_an_amount_mismatch_does_not_complete_the_order(): void
    {
        $order = $this->makePendingOrderAndPayment(250.00);

        $this->postWebhook($this->paidPayload(['amount' => 25.00]))->assertStatus(200);

        $this->assertSame('RESERVED', $this->orderRow($order)->status);
        $this->assertSame('AWAITING_PAYMENT', $this->orderRow($order)->payment_status);

        $payment = $this->paymentRow();
        $this->assertSame('AMOUNT_MISMATCH', $payment->status);
        $this->assertNotNull($payment->last_webhook_payload);
        $this->assertNull($payment->paid_at);

        $this->assertSame(0, $this->completions);
    }

    public function test_an_event_other_than_paid_is_ignored(): void
    {
        $order = $this->makePendingOrderAndPayment();

        $this->postWebhook($this->paidPayload(['event' => 'transaction.refunded']))->assertStatus(200);

        $this->assertSame('RESERVED', $this->orderRow($order)->status);
        $this->assertSame('PENDING', $this->paymentRow()->status);
    }

    public function test_a_delivery_for_an_unknown_reference_is_acknowledged_without_completing_anything(): void
    {
        $this->makePendingOrderAndPayment();

        $body = $this->paidPayload(['referenceNumber' => 'GANAP-REF-UNKNOWN']);

        $this->postWebhook($body)->assertStatus(200);

        $this->assertSame('PENDING', $this->paymentRow()->status);
    }
}
