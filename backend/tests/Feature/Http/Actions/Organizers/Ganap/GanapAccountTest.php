<?php

namespace Tests\Feature\Http\Actions\Organizers\Ganap;

use HiEvents\Http\ResponseCodes;
use HiEvents\Models\AccountConfiguration;
use HiEvents\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class GanapAccountTest extends TestCase
{
    use DatabaseTransactions;

    private const CHECKOUT_SECRET = 'first-checkout-secret';

    private const WEBHOOK_SECRET = 'first-webhook-secret';

    private string $authToken;

    private int $organizerId;

    protected function setUp(): void
    {
        parent::setUp();

        AccountConfiguration::firstOrCreate(['id' => 1], [
            'id' => 1,
            'name' => 'Default',
            'is_system_default' => true,
            'application_fees' => ['percentage' => 1.5, 'fixed' => 0],
        ]);

        [$this->authToken, $accountId] = $this->makeAuthenticatedUser();

        $this->organizerId = DB::table('organizers')->insertGetId([
            'account_id' => $accountId,
            'name' => 'Manila Events Co',
            'email' => 'organizer-'.uniqid().'@test.com',
            'currency' => 'PHP',
            'timezone' => 'Asia/Manila',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function authHeaders(): array
    {
        $this->flushGuards();

        return ['Authorization' => 'Bearer '.$this->authToken];
    }

    private function accountUrl(): string
    {
        return "/organizers/{$this->organizerId}/ganap/account";
    }

    private function configure(): void
    {
        $this->putJson($this->accountUrl(), [
            'checkout_project_uuid' => '6f1c2f9e-0000-4a00-9000-abcdefabcdef',
            'checkout_secret' => self::CHECKOUT_SECRET,
            'webhook_secret' => self::WEBHOOK_SECRET,
        ], $this->authHeaders())->assertStatus(ResponseCodes::HTTP_OK);
    }

    public function test_get_reports_an_unconfigured_organizer(): void
    {
        $response = $this->getJson($this->accountUrl(), $this->authHeaders());

        $response->assertStatus(ResponseCodes::HTTP_OK);
        $response->assertJsonPath('data.configured', false);
        $response->assertJsonPath('data.checkout_project_uuid', null);
        $response->assertJsonPath('data.has_checkout_secret', false);
        $response->assertJsonPath('data.has_webhook_secret', false);
        $this->assertStringEndsWith(
            "/public/webhooks/ganap/{$this->organizerId}",
            $response->json('data.webhook_url'),
        );
    }

    public function test_put_stores_the_account_and_get_never_returns_the_secrets(): void
    {
        $this->configure();

        $response = $this->getJson($this->accountUrl(), $this->authHeaders());

        $response->assertStatus(ResponseCodes::HTTP_OK);
        $response->assertJsonPath('data.configured', true);
        $response->assertJsonPath('data.checkout_project_uuid', '6f1c2f9e-0000-4a00-9000-abcdefabcdef');
        $response->assertJsonPath('data.has_checkout_secret', true);
        $response->assertJsonPath('data.has_webhook_secret', true);

        $payload = json_encode($response->json());
        $this->assertStringNotContainsString(self::CHECKOUT_SECRET, $payload);
        $this->assertStringNotContainsString(self::WEBHOOK_SECRET, $payload);
        $this->assertArrayNotHasKey('checkout_secret', $response->json('data'));
        $this->assertArrayNotHasKey('webhook_secret', $response->json('data'));
    }

    public function test_the_secrets_are_encrypted_at_rest(): void
    {
        $this->configure();

        $stored = DB::table('organizer_ganap_accounts')
            ->where('organizer_id', $this->organizerId)
            ->first();

        $this->assertNotSame(self::CHECKOUT_SECRET, $stored->checkout_secret);
        $this->assertSame(self::CHECKOUT_SECRET, Crypt::decryptString($stored->checkout_secret));
        $this->assertSame(self::WEBHOOK_SECRET, Crypt::decryptString($stored->webhook_secret));
    }

    public function test_put_with_the_secrets_omitted_keeps_the_stored_ones(): void
    {
        $this->configure();

        $response = $this->putJson($this->accountUrl(), [
            'checkout_project_uuid' => 'aaaaaaaa-1111-4a00-9000-abcdefabcdef',
        ], $this->authHeaders());

        $response->assertStatus(ResponseCodes::HTTP_OK);
        $response->assertJsonPath('data.checkout_project_uuid', 'aaaaaaaa-1111-4a00-9000-abcdefabcdef');
        $response->assertJsonPath('data.has_checkout_secret', true);
        $response->assertJsonPath('data.has_webhook_secret', true);

        $stored = DB::table('organizer_ganap_accounts')
            ->where('organizer_id', $this->organizerId)
            ->first();

        $this->assertSame(self::CHECKOUT_SECRET, Crypt::decryptString($stored->checkout_secret));
        $this->assertSame(self::WEBHOOK_SECRET, Crypt::decryptString($stored->webhook_secret));
    }

    public function test_put_requires_a_project_uuid(): void
    {
        $this->putJson($this->accountUrl(), [], $this->authHeaders())
            ->assertStatus(ResponseCodes::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function test_delete_removes_the_account(): void
    {
        $this->configure();

        $this->deleteJson($this->accountUrl(), [], $this->authHeaders())
            ->assertStatus(ResponseCodes::HTTP_NO_CONTENT);

        $this->assertSame(0, DB::table('organizer_ganap_accounts')
            ->where('organizer_id', $this->organizerId)
            ->count());

        $this->getJson($this->accountUrl(), $this->authHeaders())
            ->assertJsonPath('data.configured', false);
    }

    public function test_the_account_is_not_readable_without_authentication(): void
    {
        $this->flushGuards();

        $this->getJson($this->accountUrl())
            ->assertStatus(ResponseCodes::HTTP_UNAUTHORIZED);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function makeAuthenticatedUser(): array
    {
        $user = User::factory()->withAccount()->create();
        $accountId = $user->accounts()->first()->id;

        $token = JWTAuth::claims(['account_id' => $accountId])->fromUser($user);

        return [$token, $accountId];
    }

    private function flushGuards(): void
    {
        $this->app['auth']->forgetGuards();
    }
}
