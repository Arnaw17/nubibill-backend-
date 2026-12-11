<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\PaymentGatewayConfig;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use App\Models\SubscriptionPaymentEvent;
use App\Models\User;
use App\Services\Subscription\Gateway\GatewayOrderResult;
use App\Services\Subscription\Gateway\GatewayStatusResult;
use App\Services\Subscription\Gateway\GatewayWebhookEvent;
use App\Services\Subscription\Gateway\PaymentGatewayInterface;
use App\Services\Subscription\Gateway\PaytmGatewayAdapter;
use App\Services\Subscription\Gateway\RazorpayGatewayAdapter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionGatewayAndWebhookTest extends TestCase
{
    private User $owner;

    private User $admin;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role', 32)->default('OWNER');
            $table->string('status', 32)->default('ACTIVE');
            $table->boolean('is_active')->default(true);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('owner_uid', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('super_admin_id', 100)->nullable();
            $table->string('module', 100)->nullable();
            $table->string('record_id', 150)->nullable();
            $table->string('action', 100)->nullable();
            $table->json('previous_values')->nullable();
            $table->json('updated_values')->nullable();
            $table->string('status', 32)->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php'))->up();
        (require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php'))->up();

        config([
            'subscription.gateways.paytm.merchant_id' => 'PTM_MID_1',
            'subscription.gateways.paytm.merchant_key' => 'PTM_KEY_1',
            'subscription.gateways.paytm.webhook_secret' => 'PTM_WH_SEC',
            'subscription.gateways.razorpay.key_id' => 'rzp_key_1',
            'subscription.gateways.razorpay.key_secret' => 'rzp_sec_1',
            'subscription.gateways.razorpay.webhook_secret' => 'RZP_WH_SEC',
        ]);

        $this->owner = new User;
        $this->owner->forceFill([
            'id' => 'OWNER-GW',
            'name' => 'Owner GW',
            'email' => 'ownergw@example.com',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->owner->save();

        $this->admin = new User;
        $this->admin->forceFill([
            'id' => 'ADMIN-GW',
            'name' => 'Admin GW',
            'email' => 'admingw@example.com',
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->admin->save();

        $biz = new Business;
        $biz->forceFill([
            'id' => 'BIZ-GW',
            'owner_uid' => 'OWNER-GW',
            'name' => 'Gateway Biz',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => 'BIZ-GW', 'ownerUid' => 'OWNER-GW'],
        ]);
        $biz->save();

        $this->plan = Plan::create([
            'code' => 'GW_STD',
            'name' => 'Standard',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 19900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $this->plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);
        PlanLimit::create(['plan_id' => $this->plan->id, 'limit_key' => 'max_outlets', 'limit_value' => 1, 'limit_period' => 'LIFETIME']);
    }

    public function test_gateway_migration_rollback_and_rerun(): void
    {
        $migration = require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('payment_gateway_configs'));
        $this->assertFalse(Schema::hasTable('subscription_payment_attempts'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('payment_gateway_configs'));
        $this->assertTrue(Schema::hasTable('subscription_payment_attempts'));
    }

    /**
     * Replace Laravel HTTP client stubs cleanly within a test method.
     *
     * @param  array<string, mixed>|callable  $stubs
     */
    private function freshHttpFake(array|callable $stubs): void
    {
        Http::swap(new HttpFactory);
        Http::fake($stubs);
    }

    private function bindTestPrimaryAdapter(
        callable $createOrderFn,
        ?callable $fetchStatusFn = null,
    ): void {
        app()->instance('subscription.gateway.PAYTM', new class($createOrderFn, $fetchStatusFn) implements PaymentGatewayInterface
        {
            public function __construct(
                private $createOrderFn,
                private $fetchStatusFn,
            ) {}

            public function provider(): string
            {
                return PaymentGatewayConfig::PROVIDER_PAYTM;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function isIntegrationReady(): bool
            {
                return true;
            }

            public function readinessReason(): ?string
            {
                return null;
            }

            public function createOrder(SubscriptionPayment $payment, string $gatewayIdempotencyKey, array $context = []): GatewayOrderResult
            {
                return ($this->createOrderFn)($payment, $gatewayIdempotencyKey, $context);
            }

            public function fetchTransactionStatus(SubscriptionPayment $payment, SubscriptionPaymentAttempt $attempt): GatewayStatusResult
            {
                if ($this->fetchStatusFn !== null) {
                    return ($this->fetchStatusFn)($payment, $attempt);
                }

                return new GatewayStatusResult(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $attempt->external_order_id);
            }

            public function verifyWebhookSignature(string $rawBody, array $headers): bool
            {
                return false;
            }

            public function parseWebhookPayload(array $payload): GatewayWebhookEvent
            {
                return new GatewayWebhookEvent($this->provider(), GatewayWebhookEvent::STATUS_PENDING, null, null, null, null, null);
            }
        });
    }

    public function test_paytm_is_marked_not_integration_ready_cannot_be_enabled_and_razorpay_is_dynamic_primary(): void
    {
        $paytm = app(PaytmGatewayAdapter::class);
        $this->assertFalse($paytm->isIntegrationReady());
        $this->assertStringContainsString('PaytmChecksum', (string) $paytm->readinessReason());

        // Even with merchant_key configured, webhook verification fails closed without webhook_secret / readiness
        config(['subscription.gateways.paytm.webhook_secret' => null]);
        $this->assertFalse($paytm->verifyWebhookSignature('{"orderId":"x"}', ['x-paytm-signature' => 'anything']));

        Sanctum::actingAs($this->admin);
        // Gateway listing dynamically marks RAZORPAY as is_primary=true and PAYTM as not ready
        $list = $this->getJson('/api/v1/superuser/payment-gateways')->assertStatus(200);
        $paytmCfg = collect($list->json('data.gateways'))->firstWhere('provider', PaymentGatewayConfig::PROVIDER_PAYTM);
        $rzpCfg = collect($list->json('data.gateways'))->firstWhere('provider', PaymentGatewayConfig::PROVIDER_RAZORPAY);
        $this->assertFalse($paytmCfg['is_enabled']);
        $this->assertFalse($paytmCfg['is_primary']);
        $this->assertFalse($paytmCfg['is_integration_ready']);
        $this->assertTrue($rzpCfg['is_enabled']);
        $this->assertTrue($rzpCfg['is_primary']);
        $this->assertTrue($rzpCfg['is_integration_ready']);

        // SuperUser cannot enable unready PAYTM for live checkouts
        $this->putJson('/api/v1/superuser/payment-gateways/PAYTM', [
            'is_enabled' => true,
            'reason' => 'Attempt enable unready gateway',
        ])->assertStatus(422)->assertJsonPath('code', 'GATEWAY_INTEGRATION_NOT_READY');

        // Customer checkout routes directly to Razorpay while Paytm is unready; disabling Razorpay leaves 0 enabled
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_PRIMARY', 'status' => 'created'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-rzp-primary',
        ])->assertStatus(201)
            ->assertJsonPath('data.fallback_used', false)
            ->assertJsonPath('data.checkout.gateway', PaymentGatewayConfig::PROVIDER_RAZORPAY);

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', [
            'is_enabled' => false,
            'reason' => 'All gateways maintenance',
        ])->assertStatus(200)->assertJsonPath('data.online_payment_available', false);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-none-enabled',
        ])->assertStatus(503)->assertJsonPath('code', 'PAYMENT_GATEWAYS_UNAVAILABLE');
    }

    public function test_razorpay_order_payments_reconciliation_handles_captured_failed_pending_and_malformed(): void
    {
        $razorpay = app(RazorpayGatewayAdapter::class);
        $payment = SubscriptionPayment::create([
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
            'amount_paise' => 19900,
            'currency' => 'INR',
            'gateway_provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY,
            'idempotency_key' => 'idem-rzp-rec-1',
            'status' => SubscriptionPayment::STATUS_INITIATED,
        ]);
        $attempt = SubscriptionPaymentAttempt::create([
            'subscription_payment_id' => (string) $payment->id,
            'business_id' => 'BIZ-GW',
            'attempt_number' => 1,
            'gateway_provider' => PaymentGatewayConfig::PROVIDER_RAZORPAY,
            'attempt_status' => SubscriptionPaymentAttempt::STATUS_INITIATED,
            'gateway_idempotency_key' => "{$payment->id}:attempt:1:RAZORPAY",
            'external_order_id' => 'order_RZP_TEST_1',
        ]);

        // 1. Captured payment resolves actual pay_... payment ID
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_CAPTURED_1',
                    'order_id' => 'order_RZP_TEST_1',
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                ]],
            ], 200),
        ]);
        $cap = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_PAID, $cap->outcome);
        $this->assertSame('pay_RZP_CAPTURED_1', $cap->externalTransactionId);

        // 2. Customer-declined payment maps to CUSTOMER_DECLINED
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_FAIL_CUST',
                    'order_id' => 'order_RZP_TEST_1',
                    'status' => 'failed',
                    'error_source' => 'customer',
                    'error_code' => 'BAD_REQUEST_ERROR',
                    'error_reason' => 'insufficient_funds',
                    'error_description' => 'Insufficient balance in account',
                ]],
            ], 200),
        ]);
        $custDecline = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED, $custDecline->outcome);
        $this->assertSame('pay_RZP_FAIL_CUST', $custDecline->externalTransactionId);

        // 3. Technical failure maps to OUTCOME_FAILED
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_FAIL_TECH',
                    'order_id' => 'order_RZP_TEST_1',
                    'status' => 'failed',
                    'error_source' => 'bank',
                    'error_code' => 'GATEWAY_ERROR',
                    'error_reason' => 'issuer_timeout',
                ]],
            ], 200),
        ]);
        $techFail = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_FAILED, $techFail->outcome);
        $this->assertSame(SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR, $techFail->failureClassification);

        // 4. Authorized (uncaptured) -> PENDING_UNKNOWN
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_AUTH_1',
                    'order_id' => 'order_RZP_TEST_1',
                    'status' => 'authorized',
                ]],
            ], 200),
        ]);
        $pending = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $pending->outcome);

        // 5. Malformed response -> fails safely as PENDING_UNKNOWN
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response(['unexpected' => true], 200),
        ]);
        $malformed = $razorpay->fetchTransactionStatus($payment, $attempt);
        $this->assertSame(GatewayStatusResult::OUTCOME_PENDING_UNKNOWN, $malformed->outcome);
        $this->assertSame('RAZORPAY_MALFORMED_RESPONSE', $malformed->errorCode);

        // Reconciling via API endpoint still succeeds even after Razorpay is disabled for new checkouts
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/v1/superuser/payment-gateways/RAZORPAY', ['is_enabled' => false])->assertStatus(200);

        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders/order_RZP_TEST_1/payments' => Http::response([
                'entity' => 'collection',
                'count' => 1,
                'items' => [[
                    'id' => 'pay_RZP_AFTER_DISABLE',
                    'order_id' => 'order_RZP_TEST_1',
                    'amount' => 19900,
                    'currency' => 'INR',
                    'status' => 'captured',
                ]],
            ], 200),
        ]);
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/v1/subscriptions/payments/{$payment->id}?business_id=BIZ-GW&reconcile=1")
            ->assertStatus(200)
            ->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_VERIFIED)
            ->assertJsonPath('data.payment.payment_reference', 'pay_RZP_AFTER_DISABLE');
    }

    public function test_primary_outage_falls_back_to_razorpay_while_customer_decline_does_not(): void
    {
        PaymentGatewayConfig::create([
            'provider' => PaymentGatewayConfig::PROVIDER_PAYTM,
            'display_name' => 'Paytm',
            'is_enabled' => true,
            'priority' => 1,
            'mode' => 'SANDBOX',
        ]);

        $this->bindTestPrimaryAdapter(
            fn () => new GatewayOrderResult(
                succeeded: false,
                externalOrderId: 'ORDER_STUB_OUTAGE',
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_OUTAGE,
                errorCode: 'STUB_503',
                errorMessage: 'Primary gateway unavailable',
            )
        );
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_FB_1', 'status' => 'created'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $res = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-fallback-1',
        ])->assertStatus(201);

        $res->assertJsonPath('data.fallback_used', true)
            ->assertJsonPath('data.checkout.gateway', PaymentGatewayConfig::PROVIDER_RAZORPAY)
            ->assertJsonPath('data.checkout.order_id', 'order_RZP_FB_1')
            ->assertJsonPath('data.payment.gateway_provider', PaymentGatewayConfig::PROVIDER_RAZORPAY);

        $paymentId = $res->json('data.payment.id');
        $attempts = SubscriptionPaymentAttempt::where('subscription_payment_id', $paymentId)->orderBy('attempt_number')->get();
        $this->assertCount(2, $attempts);
        $this->assertSame(SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE, $attempts[0]->attempt_status);
        $this->assertSame((string) $attempts[0]->id, (string) $attempts[1]->fallback_from_attempt_id);

        // Duplicate checkout request with same idempotency_key replays without hitting Razorpay again
        $replay = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-fallback-1',
        ])->assertStatus(200);
        $replay->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.checkout.order_id', 'order_RZP_FB_1');

        // Signed Razorpay webhook verifies fallback payment and activates entitlement
        $rzpBody = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_RZP_9001',
                        'order_id' => 'order_RZP_FB_1',
                        'amount' => 19900,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'notes' => ['subscription_payment_id' => $paymentId],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => 'bad-sig',
        ], $rzpBody)->assertStatus(401)->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $rzpBody, 'RZP_WH_SEC'),
        ], $rzpBody)->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        // Customer decline on primary must NEVER fall back to Razorpay
        $this->bindTestPrimaryAdapter(
            fn () => new GatewayOrderResult(
                succeeded: false,
                externalOrderId: 'ORDER_STUB_DECLINE',
                failureClassification: SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED,
                errorCode: '227',
                errorMessage: 'Insufficient balance',
            )
        );
        $this->freshHttpFake([
            'https://api.razorpay.com/*' => fn () => $this->fail('Razorpay must not be called after customer decline.'),
        ]);

        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-decline-1',
        ])->assertStatus(402)->assertJsonPath('code', 'PAYMENT_CUSTOMER_DECLINED');

        $declinedPayment = SubscriptionPayment::where('idempotency_key', 'idem-decline-1')->firstOrFail();
        $this->assertSame(SubscriptionPayment::STATUS_FAILED, $declinedPayment->status);
        $this->assertNull($declinedPayment->business_subscription_id);
        $this->assertCount(1, $declinedPayment->attempts);
    }

    public function test_primary_timeout_reconciles_before_any_fallback_or_second_charge(): void
    {
        PaymentGatewayConfig::create([
            'provider' => PaymentGatewayConfig::PROVIDER_PAYTM,
            'display_name' => 'Paytm',
            'is_enabled' => true,
            'priority' => 1,
            'mode' => 'SANDBOX',
        ]);

        // Case 1: Timeout -> primary reconciliation returns PENDING_UNKNOWN -> NO Razorpay charge created!
        $reconcileOutcome = GatewayStatusResult::OUTCOME_PENDING_UNKNOWN;
        $this->bindTestPrimaryAdapter(
            fn (SubscriptionPayment $p) => new GatewayOrderResult(
                succeeded: false,
                externalOrderId: 'ORDER_TMO_1',
                failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT,
                errorCode: 'STUB_TIMEOUT',
                errorMessage: 'Primary timeout',
                isAmbiguous: true,
            ),
            function (SubscriptionPayment $p, SubscriptionPaymentAttempt $a) use (&$reconcileOutcome): GatewayStatusResult {
                return match ($reconcileOutcome) {
                    GatewayStatusResult::OUTCOME_PAID => new GatewayStatusResult(
                        outcome: GatewayStatusResult::OUTCOME_PAID,
                        externalOrderId: $a->external_order_id,
                        externalTransactionId: 'PRIMARY_RECONCILED_999',
                        amountPaise: 19900,
                        currency: 'INR',
                    ),
                    GatewayStatusResult::OUTCOME_FAILED => new GatewayStatusResult(
                        outcome: GatewayStatusResult::OUTCOME_FAILED,
                        externalOrderId: $a->external_order_id,
                        failureClassification: SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR,
                        errorCode: 'PRIMARY_FAILED',
                        errorMessage: 'Order not created on primary gateway',
                    ),
                    default => new GatewayStatusResult(
                        outcome: GatewayStatusResult::OUTCOME_PENDING_UNKNOWN,
                        externalOrderId: $a->external_order_id,
                        errorCode: 'PENDING',
                        errorMessage: 'Primary txn pending',
                    ),
                };
            }
        );

        $this->freshHttpFake([
            'https://api.razorpay.com/*' => fn () => $this->fail('Razorpay must NOT be charged while primary outcome is unknown.'),
        ]);

        Sanctum::actingAs($this->owner);
        $pendingRes = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-timeout-pending',
        ])->assertStatus(409)->assertJsonPath('code', 'GATEWAY_RECONCILIATION_PENDING');

        $pendingPaymentId = $pendingRes->json('errors.payment_id');
        $this->assertSame(SubscriptionPayment::STATUS_INITIATED, SubscriptionPayment::find($pendingPaymentId)?->status);

        // Primary reconciliation confirms PAID -> verified & activated without Razorpay!
        $reconcileOutcome = GatewayStatusResult::OUTCOME_PAID;
        $this->getJson("/api/v1/subscriptions/payments/{$pendingPaymentId}?business_id=BIZ-GW&reconcile=1")
            ->assertStatus(200)
            ->assertJsonPath('data.payment.status', SubscriptionPayment::STATUS_VERIFIED)
            ->assertJsonPath('data.subscription.status', BusinessSubscription::STATUS_ACTIVE);

        // Case 2: Timeout -> primary reconciliation confirms FAILED -> safe fallback to Razorpay
        $reconcileOutcome = GatewayStatusResult::OUTCOME_FAILED;
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_AFTER_RECON', 'status' => 'created'], 200),
        ]);

        $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-timeout-failed',
        ])->assertStatus(201)->assertJsonPath('data.checkout.order_id', 'order_RZP_AFTER_RECON');
    }

    public function test_webhook_signature_ownership_amount_missing_order_id_and_replay_idempotency(): void
    {
        $this->freshHttpFake([
            'https://api.razorpay.com/v1/orders' => Http::response(['id' => 'order_RZP_WH_1', 'status' => 'created'], 200),
        ]);

        Sanctum::actingAs($this->owner);
        $init = $this->postJson('/api/v1/subscriptions/purchases', [
            'business_id' => 'BIZ-GW',
            'plan_id' => $this->plan->id,
            'idempotency_key' => 'idem-wh-1',
        ])->assertStatus(201);

        $orderId = $init->json('data.checkout.order_id');
        $paymentId = $init->json('data.payment.id');

        // 0. Webhook missing external order ID rejected even when subscription_payment_id note is present
        $missingOrderPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_NO_ORDER',
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $missingOrderPayload, 'RZP_WH_SEC'),
        ], $missingOrderPayload)->assertStatus(422)->assertJsonPath('code', 'WEBHOOK_ORDER_ID_REQUIRED');

        // 1. Invalid signature rejected
        $validPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_WH_1',
                'order_id' => $orderId,
                'amount' => 19900,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => 'tampered-sig',
        ], $validPayload)->assertStatus(401)->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');

        // 2. Tampered amount rejected even when signed with webhook secret
        $wrongAmountPayload = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_RZP_WH_1',
                'order_id' => $orderId,
                'amount' => 100,
                'currency' => 'INR',
                'status' => 'captured',
                'notes' => ['subscription_payment_id' => $paymentId],
            ]]],
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $wrongAmountPayload, 'RZP_WH_SEC'),
        ], $wrongAmountPayload)->assertStatus(422)->assertJsonPath('code', 'WEBHOOK_AMOUNT_MISMATCH');

        // 3. Valid signed webhook verifies & activates entitlement
        $validSig = hash_hmac('sha256', $validPayload, 'RZP_WH_SEC');
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $validSig,
        ], $validPayload)->assertStatus(200)
            ->assertJsonPath('data.processed', true)
            ->assertJsonPath('data.payment_status', SubscriptionPayment::STATUS_VERIFIED);

        // 4. Duplicate/replayed notification is idempotent & does not create a second subscription
        $this->call('POST', '/api/v1/webhooks/payments/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $validSig,
        ], $validPayload)->assertStatus(200)
            ->assertJsonPath('data.idempotent_replay', true);

        $this->assertSame(1, BusinessSubscription::where('business_id', 'BIZ-GW')->count());
        $this->assertGreaterThanOrEqual(2, SubscriptionPaymentEvent::where('payment_id', $paymentId)->count());
    }
}
