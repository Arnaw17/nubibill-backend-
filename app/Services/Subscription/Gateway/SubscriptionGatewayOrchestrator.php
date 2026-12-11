<?php

namespace App\Services\Subscription\Gateway;

use App\Exceptions\SubscriptionException;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAttempt;
use App\Services\Subscription\SubscriptionLedgerService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Coordinates gateway-agnostic public subscription purchases across primary (Paytm)
 * and fallback (Razorpay) gateways with reconciliation-first timeout safety and
 * signed webhook verification.
 */
class SubscriptionGatewayOrchestrator
{
    public function __construct(
        private readonly GatewayRegistryService $registry,
        private readonly SubscriptionPurchaseService $purchases,
        private readonly SubscriptionLedgerService $ledger,
    ) {}

    /**
     * Initiate or resume an idempotent online payment checkout for a public subscription plan.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function initiateCheckout(
        string $businessId,
        int $planId,
        string $actorId,
        ?string $idempotencyKey = null,
        array $context = [],
        ?CarbonImmutable $atUtc = null,
    ): array {
        $enabledProviders = $this->registry->orderedEnabledProviders();
        if ($enabledProviders === []) {
            throw new SubscriptionException(
                'Online payments are temporarily unavailable because all configured payment gateways are disabled. Please try again later or contact support.',
                'PAYMENT_GATEWAYS_UNAVAILABLE',
                503
            );
        }

        $primaryProvider = $enabledProviders[0];

        $payment = $this->purchases->initiatePublicPurchase(
            businessId: $businessId,
            planId: $planId,
            actorType: SubscriptionAuditLog::ACTOR_OWNER,
            actorId: $actorId,
            gatewayProvider: $primaryProvider,
            idempotencyKey: $idempotencyKey,
            metadata: [
                'channel' => 'ONLINE_CHECKOUT',
                'enabled_gateways_snapshot' => $enabledProviders,
            ],
            atUtc: $atUtc,
        );

        // If payment already reached VERIFIED (idempotent replay), return verified state immediately.
        if (strtoupper((string) $payment->status) === SubscriptionPayment::STATUS_VERIFIED) {
            return [
                'payment' => $payment->fresh(['attempts', 'events']),
                'subscription' => $payment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                'checkout' => null,
                'fallback_used' => false,
                'idempotent_replay' => true,
            ];
        }

        if (in_array(strtoupper((string) $payment->status), [
            SubscriptionPayment::STATUS_FAILED,
            SubscriptionPayment::STATUS_CANCELLED,
            SubscriptionPayment::STATUS_REFUNDED,
        ], true)) {
            throw new SubscriptionException(
                "Payment '{$payment->id}' is already in terminal status '{$payment->status}' for this idempotency key.",
                'PAYMENT_TERMINAL_FOR_IDEMPOTENCY_KEY',
                409,
                ['payment_id' => (string) $payment->id, 'payment_status' => $payment->status]
            );
        }

        // Check existing attempts for idempotent replay or unresolved ambiguous timeout.
        $existingAttempts = SubscriptionPaymentAttempt::query()
            ->where('subscription_payment_id', (string) $payment->id)
            ->orderBy('attempt_number')
            ->get();

        $latestAttempt = $existingAttempts->last();
        if ($latestAttempt) {
            if ($latestAttempt->attempt_status === SubscriptionPaymentAttempt::STATUS_INITIATED
                && $latestAttempt->external_order_id !== null) {
                $existingPayload = $latestAttempt->gateway_response_payload['checkout_payload'] ?? null;

                return [
                    'payment' => $payment->fresh(['attempts', 'events']),
                    'subscription' => $payment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                    'checkout' => is_array($existingPayload) ? $existingPayload : [
                        'gateway' => $latestAttempt->gateway_provider,
                        'order_id' => $latestAttempt->external_order_id,
                        'amount_paise' => (int) $payment->amount_paise,
                        'currency' => (string) $payment->currency,
                    ],
                    'fallback_used' => $existingAttempts->count() > 1,
                    'idempotent_replay' => true,
                ];
            }

            if ($latestAttempt->is_ambiguous || $latestAttempt->attempt_status === SubscriptionPaymentAttempt::STATUS_TIMED_OUT) {
                return $this->reconcileAttemptOutcome($payment, $latestAttempt, $enabledProviders, $actorId, $context, $atUtc);
            }
        }

        // Reserve attempt #1 cleanly before calling external HTTP gateway.
        $attempt1 = $this->reserveAttempt($payment, $primaryProvider, $atUtc);
        $adapter1 = $this->registry->adapterFor($primaryProvider);
        $orderResult1 = $adapter1->createOrder($payment, $attempt1->gateway_idempotency_key, array_merge($context, [
            'attempt_number' => $attempt1->attempt_number,
        ]));

        $attempt1 = $this->recordAttemptOrderResult($payment, $attempt1, $orderResult1, $atUtc);

        if ($orderResult1->succeeded) {
            return [
                'payment' => $payment->fresh(['attempts', 'events']),
                'subscription' => $payment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                'checkout' => $orderResult1->checkoutPayload,
                'fallback_used' => false,
                'idempotent_replay' => false,
            ];
        }

        // Timeout or ambiguous primary outcome: ALWAYS reconcile primary gateway first before ever creating a fallback charge.
        if ($orderResult1->isAmbiguous
            || $orderResult1->failureClassification === SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT
            || $orderResult1->failureClassification === SubscriptionPaymentAttempt::FAILURE_AMBIGUOUS_OUTCOME) {
            return $this->reconcileAttemptOutcome($payment, $attempt1, $enabledProviders, $actorId, $context, $atUtc);
        }

        // Customer declines must never trigger automatic fallback.
        if ($orderResult1->failureClassification === SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED) {
            $this->purchases->recordPaymentFailure(
                businessId: $businessId,
                paymentId: (string) $payment->id,
                failureReason: $orderResult1->errorMessage ?? 'Payment declined by customer or issuer',
                actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                actorId: $primaryProvider,
                externalReference: $orderResult1->externalOrderId,
                atUtc: $atUtc,
            );

            throw new SubscriptionException(
                $orderResult1->errorMessage ?? 'Payment was declined by customer or issuer.',
                'PAYMENT_CUSTOMER_DECLINED',
                402,
                ['payment_id' => (string) $payment->id, 'gateway' => $primaryProvider, 'fallback_attempted' => false]
            );
        }

        // Confirmed non-ambiguous technical failure/outage on primary -> attempt fallback if another gateway is enabled.
        $fallbackProvider = $this->findNextFallbackProvider($enabledProviders, $primaryProvider);
        if ($fallbackProvider !== null) {
            return $this->attemptFallbackGateway(
                payment: $payment,
                failedAttempt: $attempt1,
                fallbackProvider: $fallbackProvider,
                actorId: $actorId,
                context: $context,
                primaryFailureReason: $orderResult1->errorMessage ?? 'Primary gateway unavailable',
                atUtc: $atUtc,
            );
        }

        $this->purchases->recordPaymentFailure(
            businessId: $businessId,
            paymentId: (string) $payment->id,
            failureReason: $orderResult1->errorMessage ?? 'Primary payment gateway unavailable',
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $primaryProvider,
            externalReference: $orderResult1->externalOrderId,
            atUtc: $atUtc,
        );

        throw new SubscriptionException(
            $orderResult1->errorMessage ?? 'Payment gateway failed to initiate payment.',
            $orderResult1->errorCode ?? 'GATEWAY_INITIATION_FAILED',
            502,
            ['payment_id' => (string) $payment->id, 'gateway' => $primaryProvider, 'fallback_attempted' => false]
        );
    }

    /**
     * Reconcile an initiated or ambiguous payment with the external gateway.
     *
     * @return array<string, mixed>
     */
    public function reconcilePayment(
        string $businessId,
        string $paymentId,
        string $actorType,
        string $actorId,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $payment = SubscriptionPayment::query()
            ->where('id', $paymentId)
            ->where('business_id', $businessId)
            ->first();

        if (! $payment) {
            throw new SubscriptionException('Payment record not found.', 'PAYMENT_NOT_FOUND', 404);
        }

        if (strtoupper((string) $payment->status) !== SubscriptionPayment::STATUS_INITIATED) {
            return [
                'payment' => $payment->fresh(['attempts', 'events']),
                'subscription' => $payment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                'reconciled' => false,
                'status' => $payment->status,
            ];
        }

        $latestAttempt = SubscriptionPaymentAttempt::query()
            ->where('subscription_payment_id', (string) $payment->id)
            ->orderByDesc('attempt_number')
            ->first();

        if (! $latestAttempt) {
            throw new SubscriptionException(
                'No gateway attempt exists to reconcile for this payment.',
                'NO_GATEWAY_ATTEMPT',
                409
            );
        }

        $adapter = $this->registry->adapterFor($latestAttempt->gateway_provider);
        $statusResult = $adapter->fetchTransactionStatus($payment, $latestAttempt);

        return $this->applyStatusResult($payment, $latestAttempt, $statusResult, $actorType, $actorId, $atUtc);
    }

    /**
     * Verify signature, verify transaction ownership & amount, and apply webhook idempotently.
     *
     * @param  array<string, string|array<int, string>|null>  $headers
     * @return array<string, mixed>
     */
    public function handleWebhook(
        string $provider,
        string $rawBody,
        array $headers,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $adapter = $this->registry->adapterFor($provider);

        if (! $adapter->verifyWebhookSignature($rawBody, $headers)) {
            throw new SubscriptionException(
                'Webhook signature verification failed.',
                'INVALID_WEBHOOK_SIGNATURE',
                401
            );
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            throw new SubscriptionException('Webhook payload must be valid JSON.', 'INVALID_WEBHOOK_PAYLOAD', 400);
        }

        $event = $adapter->parseWebhookPayload($payload);
        if ($event->externalOrderId === null || trim($event->externalOrderId) === '') {
            throw new SubscriptionException(
                'Webhook payload must include a gateway order reference.',
                'WEBHOOK_ORDER_ID_REQUIRED',
                422
            );
        }

        $matchingAttempts = SubscriptionPaymentAttempt::query()
            ->where('gateway_provider', $event->provider)
            ->where('external_order_id', trim($event->externalOrderId))
            ->get();

        if ($matchingAttempts->count() > 1) {
            throw new SubscriptionException(
                'Webhook order reference matched multiple payment attempts and cannot be resolved safely.',
                'AMBIGUOUS_WEBHOOK_ATTEMPT',
                409
            );
        }

        $attempt = $matchingAttempts->first();
        if (! $attempt) {
            throw new SubscriptionException(
                'No matching gateway payment attempt found for webhook.',
                'WEBHOOK_ATTEMPT_NOT_FOUND',
                404
            );
        }

        if ($event->paymentId !== null && $event->paymentId !== '' && (string) $attempt->subscription_payment_id !== $event->paymentId) {
            throw new SubscriptionException(
                'Webhook payment ownership mismatch.',
                'WEBHOOK_OWNERSHIP_MISMATCH',
                403
            );
        }

        $payment = SubscriptionPayment::query()->find($attempt->subscription_payment_id);
        if (! $payment) {
            throw new SubscriptionException('Associated subscription payment not found.', 'PAYMENT_NOT_FOUND', 404);
        }

        if ($event->amountPaise !== null && (int) $event->amountPaise !== (int) $payment->amount_paise) {
            throw new SubscriptionException(
                'Webhook transaction amount mismatch.',
                'WEBHOOK_AMOUNT_MISMATCH',
                422
            );
        }

        if ($event->currency !== null && strtoupper($event->currency) !== strtoupper((string) $payment->currency)) {
            throw new SubscriptionException(
                'Webhook transaction currency mismatch.',
                'WEBHOOK_CURRENCY_MISMATCH',
                422
            );
        }

        return $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
            $payment,
            $attempt,
            $event,
        ): array {
            $lockedPayment = SubscriptionPayment::query()->where('id', (string) $payment->id)->lockForUpdate()->firstOrFail();
            $lockedAttempt = SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();

            $currentStatus = strtoupper((string) $lockedPayment->status);

            // Idempotent handling of duplicate/replayed notifications.
            if ($currentStatus === SubscriptionPayment::STATUS_VERIFIED) {
                $existingRef = (string) ($lockedPayment->payment_reference ?? '');
                if ($event->status === GatewayWebhookEvent::STATUS_VERIFIED
                    && ($event->externalTransactionId === null || $existingRef === $event->externalTransactionId)) {
                    return [
                        'processed' => false,
                        'idempotent_replay' => true,
                        'payment' => $lockedPayment->fresh(['attempts', 'events']),
                        'subscription' => $lockedPayment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                    ];
                }

                throw new SubscriptionException(
                    'Payment is already verified; conflicting webhook notification rejected.',
                    'WEBHOOK_CONFLICT_ALREADY_VERIFIED',
                    409
                );
            }

            if ($currentStatus === SubscriptionPayment::STATUS_FAILED && $event->status === GatewayWebhookEvent::STATUS_FAILED) {
                return [
                    'processed' => false,
                    'idempotent_replay' => true,
                    'payment' => $lockedPayment->fresh(['attempts', 'events']),
                    'subscription' => null,
                ];
            }

            if ($currentStatus !== SubscriptionPayment::STATUS_INITIATED) {
                throw new SubscriptionException(
                    "Webhook cannot update payment in status '{$currentStatus}'.",
                    'INVALID_PAYMENT_STATE_FOR_WEBHOOK',
                    409
                );
            }

            if ($event->status === GatewayWebhookEvent::STATUS_VERIFIED) {
                $lockedPayment->gateway_provider = $event->provider;
                $lockedPayment->save();

                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_VERIFIED;
                $lockedAttempt->external_transaction_id = $event->externalTransactionId ?? $lockedAttempt->external_order_id;
                $lockedAttempt->is_ambiguous = false;
                $lockedAttempt->reconciled_at = $nowUtc;
                $lockedAttempt->save();

                $verified = $this->purchases->verifyPaymentAndCreateEntitlement(
                    businessId: (string) $lockedPayment->business_id,
                    paymentId: (string) $lockedPayment->id,
                    actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                    actorId: $event->provider.'_WEBHOOK',
                    paymentReference: $event->externalTransactionId ?? ($event->externalOrderId ?? 'WEBHOOK_VERIFIED'),
                    atUtc: $nowUtc,
                );

                return [
                    'processed' => true,
                    'idempotent_replay' => false,
                    'payment' => $verified['payment']->fresh(['attempts', 'events']),
                    'subscription' => $verified['subscription'],
                ];
            }

            if ($event->status === GatewayWebhookEvent::STATUS_FAILED) {
                $lockedAttempt->attempt_status = $event->failureClassification === SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED
                    ? SubscriptionPaymentAttempt::STATUS_CUSTOMER_DECLINED
                    : SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE;
                $lockedAttempt->failure_classification = $event->failureClassification;
                $lockedAttempt->external_transaction_id = $event->externalTransactionId;
                $lockedAttempt->error_message = $event->failureReason;
                $lockedAttempt->is_ambiguous = false;
                $lockedAttempt->reconciled_at = $nowUtc;
                $lockedAttempt->save();

                $failed = $this->purchases->recordPaymentFailure(
                    businessId: (string) $lockedPayment->business_id,
                    paymentId: (string) $lockedPayment->id,
                    failureReason: $event->failureReason ?? 'Gateway webhook confirmed payment failure',
                    actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                    actorId: $event->provider.'_WEBHOOK',
                    externalReference: $event->externalTransactionId ?? $event->externalOrderId,
                    atUtc: $nowUtc,
                );

                return [
                    'processed' => true,
                    'idempotent_replay' => false,
                    'payment' => $failed->fresh(['attempts', 'events']),
                    'subscription' => null,
                ];
            }

            // Pending/intermediate webhook leaves payment INITIATED and logs an immutable payment event.
            $this->ledger->recordPaymentEvent(
                payment: $lockedPayment,
                fromStatus: SubscriptionPayment::STATUS_INITIATED,
                toStatus: SubscriptionPayment::STATUS_INITIATED,
                actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                actorId: $event->provider.'_WEBHOOK',
                externalReference: $event->externalTransactionId ?? $event->externalOrderId,
                reason: 'Gateway webhook reported pending status',
                payload: ['gateway_attempt_id' => (string) $lockedAttempt->id],
                occurredAtUtc: $nowUtc,
            );

            return [
                'processed' => true,
                'idempotent_replay' => false,
                'payment' => $lockedPayment->fresh(['attempts', 'events']),
                'subscription' => null,
            ];
        }, $atUtc);
    }

    /**
     * @param  list<string>  $enabledProviders
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function reconcileAttemptOutcome(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
        array $enabledProviders,
        string $actorId,
        array $context,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $adapter = $this->registry->adapterFor($attempt->gateway_provider);
        $statusResult = $adapter->fetchTransactionStatus($payment, $attempt);

        if ($statusResult->outcome === GatewayStatusResult::OUTCOME_PAID) {
            return $this->applyStatusResult(
                $payment,
                $attempt,
                $statusResult,
                SubscriptionAuditLog::ACTOR_GATEWAY,
                $attempt->gateway_provider.'_RECONCILE',
                $atUtc
            );
        }

        if ($statusResult->outcome === GatewayStatusResult::OUTCOME_PENDING_UNKNOWN) {
            $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use ($payment, $attempt, $statusResult): void {
                $lockedAttempt = SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_RECONCILING;
                $lockedAttempt->is_ambiguous = true;
                $lockedAttempt->error_code = $statusResult->errorCode ?? $lockedAttempt->error_code;
                $lockedAttempt->error_message = $statusResult->errorMessage ?? $lockedAttempt->error_message;
                $lockedAttempt->save();

                $this->ledger->recordPaymentEvent(
                    payment: $payment,
                    fromStatus: SubscriptionPayment::STATUS_INITIATED,
                    toStatus: SubscriptionPayment::STATUS_INITIATED,
                    actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                    actorId: $lockedAttempt->gateway_provider.'_RECONCILE',
                    externalReference: $lockedAttempt->external_order_id,
                    reason: 'Ambiguous primary gateway outcome still pending; fallback suppressed to prevent duplicate charge',
                    payload: ['attempt_id' => (string) $lockedAttempt->id, 'error_code' => $statusResult->errorCode],
                    occurredAtUtc: $nowUtc,
                );
            }, $atUtc);

            throw new SubscriptionException(
                'Primary payment gateway transaction status is currently unconfirmed. Please check status again before starting another payment attempt.',
                'GATEWAY_RECONCILIATION_PENDING',
                409,
                [
                    'payment_id' => (string) $payment->id,
                    'gateway' => $attempt->gateway_provider,
                    'reconciliation_required' => true,
                    'fallback_attempted' => false,
                ]
            );
        }

        if ($statusResult->outcome === GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED) {
            $this->applyStatusResult(
                $payment,
                $attempt,
                $statusResult,
                SubscriptionAuditLog::ACTOR_GATEWAY,
                $attempt->gateway_provider.'_RECONCILE',
                $atUtc
            );

            throw new SubscriptionException(
                $statusResult->errorMessage ?? 'Payment declined after reconciliation.',
                'PAYMENT_CUSTOMER_DECLINED',
                402,
                ['payment_id' => (string) $payment->id, 'gateway' => $attempt->gateway_provider, 'fallback_attempted' => false]
            );
        }

        // Confirmed FAILED / NOT_PAID after reconciliation -> safe to try fallback if enabled!
        $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use ($payment, $attempt, $statusResult): void {
            $lockedAttempt = SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();
            $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE;
            $lockedAttempt->failure_classification = $statusResult->failureClassification ?? SubscriptionPaymentAttempt::FAILURE_GATEWAY_TECHNICAL_ERROR;
            $lockedAttempt->error_code = $statusResult->errorCode;
            $lockedAttempt->error_message = $statusResult->errorMessage;
            $lockedAttempt->is_ambiguous = false;
            $lockedAttempt->reconciled_at = $nowUtc;
            $lockedAttempt->save();

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: SubscriptionPayment::STATUS_INITIATED,
                toStatus: SubscriptionPayment::STATUS_INITIATED,
                actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                actorId: $lockedAttempt->gateway_provider.'_RECONCILE',
                externalReference: $lockedAttempt->external_order_id,
                reason: 'Reconciled timed-out primary attempt as failed (not charged); eligible for fallback',
                payload: ['attempt_id' => (string) $lockedAttempt->id],
                occurredAtUtc: $nowUtc,
            );
        }, $atUtc);

        $fallbackProvider = $this->findNextFallbackProvider($enabledProviders, $attempt->gateway_provider);
        if ($fallbackProvider !== null) {
            return $this->attemptFallbackGateway(
                payment: $payment,
                failedAttempt: $attempt,
                fallbackProvider: $fallbackProvider,
                actorId: $actorId,
                context: $context,
                primaryFailureReason: $statusResult->errorMessage ?? 'Primary gateway failed after reconciliation',
                atUtc: $atUtc,
            );
        }

        $this->purchases->recordPaymentFailure(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            failureReason: $statusResult->errorMessage ?? 'Primary gateway failed and no fallback gateway is available',
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $attempt->gateway_provider.'_RECONCILE',
            externalReference: $attempt->external_order_id,
            atUtc: $atUtc,
        );

        throw new SubscriptionException(
            $statusResult->errorMessage ?? 'Payment failed and no fallback gateway is available.',
            'GATEWAY_RECONCILED_FAILED',
            502,
            ['payment_id' => (string) $payment->id]
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function attemptFallbackGateway(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $failedAttempt,
        string $fallbackProvider,
        string $actorId,
        array $context,
        string $primaryFailureReason,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $fallbackAttempt = $this->reserveAttempt($payment, $fallbackProvider, $atUtc, $failedAttempt);
        $fallbackAdapter = $this->registry->adapterFor($fallbackProvider);
        $orderResult = $fallbackAdapter->createOrder($payment, $fallbackAttempt->gateway_idempotency_key, array_merge($context, [
            'attempt_number' => $fallbackAttempt->attempt_number,
        ]));

        $fallbackAttempt = $this->recordAttemptOrderResult($payment, $fallbackAttempt, $orderResult, $atUtc);

        if ($orderResult->succeeded) {
            return [
                'payment' => $payment->fresh(['attempts', 'events']),
                'subscription' => $payment->subscription?->fresh(['featureSnapshots', 'limitSnapshots']),
                'checkout' => $orderResult->checkoutPayload,
                'fallback_used' => true,
                'primary_failure_reason' => $primaryFailureReason,
                'idempotent_replay' => false,
            ];
        }

        if ($orderResult->isAmbiguous || $orderResult->failureClassification === SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT) {
            throw new SubscriptionException(
                'Fallback gateway timed out; reconciliation is required before retrying.',
                'GATEWAY_RECONCILIATION_PENDING',
                409,
                ['payment_id' => (string) $payment->id, 'gateway' => $fallbackProvider, 'reconciliation_required' => true]
            );
        }

        $this->purchases->recordPaymentFailure(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            failureReason: $orderResult->errorMessage ?? 'Both primary and fallback gateways failed',
            actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
            actorId: $fallbackProvider,
            externalReference: $orderResult->externalOrderId,
            atUtc: $atUtc,
        );

        throw new SubscriptionException(
            $orderResult->errorMessage ?? 'Unable to initiate payment with fallback gateway.',
            $orderResult->errorCode ?? 'FALLBACK_GATEWAY_FAILED',
            502,
            ['payment_id' => (string) $payment->id, 'gateway' => $fallbackProvider, 'fallback_attempted' => true]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function applyStatusResult(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
        GatewayStatusResult $statusResult,
        string $actorType,
        string $actorId,
        ?CarbonImmutable $atUtc = null,
    ): array {
        if ($statusResult->outcome === GatewayStatusResult::OUTCOME_PAID) {
            if ($statusResult->amountPaise !== null && $statusResult->amountPaise !== (int) $payment->amount_paise) {
                throw new SubscriptionException(
                    'Reconciled gateway amount does not match expected payment amount.',
                    'RECONCILIATION_AMOUNT_MISMATCH',
                    422
                );
            }

            return $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
                $payment,
                $attempt,
                $statusResult,
                $actorType,
                $actorId,
            ): array {
                $lockedPayment = SubscriptionPayment::query()->where('id', (string) $payment->id)->lockForUpdate()->firstOrFail();
                $lockedAttempt = SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();

                $lockedPayment->gateway_provider = $lockedAttempt->gateway_provider;
                $lockedPayment->save();

                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_VERIFIED;
                $lockedAttempt->external_transaction_id = $statusResult->externalTransactionId ?? $lockedAttempt->external_order_id;
                $lockedAttempt->is_ambiguous = false;
                $lockedAttempt->reconciled_at = $nowUtc;
                $lockedAttempt->save();

                $verified = $this->purchases->verifyPaymentAndCreateEntitlement(
                    businessId: (string) $lockedPayment->business_id,
                    paymentId: (string) $lockedPayment->id,
                    actorType: $actorType,
                    actorId: $actorId,
                    paymentReference: $statusResult->externalTransactionId ?? ($lockedAttempt->external_order_id ?? 'RECONCILED_PAID'),
                    atUtc: $nowUtc,
                );

                return [
                    'payment' => $verified['payment']->fresh(['attempts', 'events']),
                    'subscription' => $verified['subscription'],
                    'reconciled' => true,
                    'status' => SubscriptionPayment::STATUS_VERIFIED,
                ];
            }, $atUtc);
        }

        if (in_array($statusResult->outcome, [GatewayStatusResult::OUTCOME_FAILED, GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED], true)) {
            $failed = $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
                $payment,
                $attempt,
                $statusResult,
                $actorType,
                $actorId,
            ): SubscriptionPayment {
                $lockedAttempt = SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();
                $lockedAttempt->attempt_status = $statusResult->outcome === GatewayStatusResult::OUTCOME_CUSTOMER_DECLINED
                    ? SubscriptionPaymentAttempt::STATUS_CUSTOMER_DECLINED
                    : SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE;
                $lockedAttempt->failure_classification = $statusResult->failureClassification;
                $lockedAttempt->error_code = $statusResult->errorCode;
                $lockedAttempt->error_message = $statusResult->errorMessage;
                $lockedAttempt->is_ambiguous = false;
                $lockedAttempt->reconciled_at = $nowUtc;
                $lockedAttempt->save();

                return $this->purchases->recordPaymentFailure(
                    businessId: (string) $payment->business_id,
                    paymentId: (string) $payment->id,
                    failureReason: $statusResult->errorMessage ?? 'Reconciliation confirmed payment failure',
                    actorType: $actorType,
                    actorId: $actorId,
                    externalReference: $statusResult->externalTransactionId ?? $attempt->external_order_id,
                    atUtc: $nowUtc,
                );
            }, $atUtc);

            return [
                'payment' => $failed->fresh(['attempts', 'events']),
                'subscription' => null,
                'reconciled' => true,
                'status' => SubscriptionPayment::STATUS_FAILED,
            ];
        }

        return [
            'payment' => $payment->fresh(['attempts', 'events']),
            'subscription' => null,
            'reconciled' => false,
            'status' => $payment->status,
            'message' => $statusResult->errorMessage ?? 'Transaction outcome remains pending with gateway.',
        ];
    }

    private function reserveAttempt(
        SubscriptionPayment $payment,
        string $provider,
        ?CarbonImmutable $atUtc = null,
        ?SubscriptionPaymentAttempt $fallbackFrom = null,
    ): SubscriptionPaymentAttempt {
        return $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
            $payment,
            $provider,
            $fallbackFrom,
        ): SubscriptionPaymentAttempt {
            $lockedPayment = SubscriptionPayment::query()->where('id', (string) $payment->id)->lockForUpdate()->firstOrFail();
            $nextNumber = ((int) (SubscriptionPaymentAttempt::query()
                ->where('subscription_payment_id', (string) $lockedPayment->id)
                ->max('attempt_number') ?? 0)) + 1;

            $attemptKey = "{$lockedPayment->id}:attempt:{$nextNumber}:{$provider}";

            if ($fallbackFrom !== null) {
                $lockedPayment->gateway_provider = $provider;
                $lockedPayment->save();

                $this->ledger->recordPaymentEvent(
                    payment: $lockedPayment,
                    fromStatus: $lockedPayment->status,
                    toStatus: $lockedPayment->status,
                    actorType: SubscriptionAuditLog::ACTOR_SYSTEM,
                    actorId: 'GATEWAY_ORCHESTRATOR',
                    externalReference: $fallbackFrom->external_order_id,
                    reason: "Automatic fallback from {$fallbackFrom->gateway_provider} to {$provider}",
                    payload: [
                        'fallback_from_attempt_id' => (string) $fallbackFrom->id,
                        'fallback_to_provider' => $provider,
                        'attempt_number' => $nextNumber,
                    ],
                    occurredAtUtc: $nowUtc,
                );
            }

            return SubscriptionPaymentAttempt::create([
                'id' => (string) Str::uuid(),
                'subscription_payment_id' => (string) $lockedPayment->id,
                'business_id' => (string) $lockedPayment->business_id,
                'attempt_number' => $nextNumber,
                'gateway_provider' => $provider,
                'attempt_status' => SubscriptionPaymentAttempt::STATUS_INITIATED,
                'gateway_idempotency_key' => $attemptKey,
                'fallback_from_attempt_id' => $fallbackFrom ? (string) $fallbackFrom->id : null,
            ]);
        }, $atUtc);
    }

    private function recordAttemptOrderResult(
        SubscriptionPayment $payment,
        SubscriptionPaymentAttempt $attempt,
        GatewayOrderResult $result,
        ?CarbonImmutable $atUtc = null,
    ): SubscriptionPaymentAttempt {
        return $this->ledger->withBusinessLock((string) $payment->business_id, function ($business, CarbonImmutable $nowUtc) use (
            $payment,
            $attempt,
            $result,
        ): SubscriptionPaymentAttempt {
            $lockedAttempt = SubscriptionPaymentAttempt::query()->where('id', (string) $attempt->id)->lockForUpdate()->firstOrFail();

            $lockedAttempt->external_order_id = $result->externalOrderId;
            $lockedAttempt->external_transaction_id = $result->externalTransactionId;
            $lockedAttempt->failure_classification = $result->failureClassification;
            $lockedAttempt->error_code = $result->errorCode;
            $lockedAttempt->error_message = $result->errorMessage;
            $lockedAttempt->is_ambiguous = $result->isAmbiguous;
            $lockedAttempt->gateway_response_payload = [
                'checkout_payload' => $result->checkoutPayload,
                'raw' => $result->rawResponse,
            ];

            if ($result->succeeded) {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_INITIATED;
            } elseif ($result->failureClassification === SubscriptionPaymentAttempt::FAILURE_CUSTOMER_DECLINED) {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_CUSTOMER_DECLINED;
            } elseif ($result->isAmbiguous || $result->failureClassification === SubscriptionPaymentAttempt::FAILURE_GATEWAY_TIMEOUT) {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_TIMED_OUT;
            } else {
                $lockedAttempt->attempt_status = SubscriptionPaymentAttempt::STATUS_TECHNICAL_FAILURE;
            }

            $lockedAttempt->save();

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: $payment->status,
                toStatus: $payment->status,
                actorType: SubscriptionAuditLog::ACTOR_GATEWAY,
                actorId: $lockedAttempt->gateway_provider,
                externalReference: $result->externalOrderId,
                reason: $result->succeeded
                    ? "Gateway order created via {$lockedAttempt->gateway_provider}"
                    : ($result->errorMessage ?? "Gateway {$lockedAttempt->gateway_provider} attempt failed"),
                payload: [
                    'attempt_id' => (string) $lockedAttempt->id,
                    'attempt_number' => (int) $lockedAttempt->attempt_number,
                    'attempt_status' => $lockedAttempt->attempt_status,
                    'failure_classification' => $lockedAttempt->failure_classification,
                    'is_ambiguous' => $lockedAttempt->is_ambiguous,
                ],
                occurredAtUtc: $nowUtc,
            );

            return $lockedAttempt->fresh();
        }, $atUtc);
    }

    /**
     * @param  list<string>  $enabledProviders
     */
    private function findNextFallbackProvider(array $enabledProviders, string $currentProvider): ?string
    {
        foreach ($enabledProviders as $provider) {
            if ($provider !== $currentProvider) {
                return $provider;
            }
        }

        return null;
    }
}
