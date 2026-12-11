<?php

namespace App\Services\Subscription;

use App\Exceptions\SubscriptionException;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;

/**
 * Handles public plan purchases, private plan assignments, and payment verification
 * under business-level locks and idempotency guarantees.
 */
class SubscriptionPurchaseService
{
    public function __construct(
        private readonly SubscriptionLedgerService $ledger,
        private readonly SubscriptionSnapshotService $snapshots,
        private readonly SubscriptionLifecycleService $lifecycle,
    ) {}

    /**
     * Initiate a public plan payment attempt without creating an entitlement yet.
     */
    public function initiatePublicPurchase(
        string $businessId,
        int $planId,
        string $actorType,
        string $actorId,
        string $gatewayProvider,
        ?string $idempotencyKey = null,
        ?string $externalTransactionRef = null,
        ?array $metadata = null,
        ?CarbonImmutable $atUtc = null,
    ): SubscriptionPayment {
        $normalizedGateway = strtoupper(trim($gatewayProvider));
        if ($normalizedGateway === '') {
            throw new SubscriptionException(
                'Payment gateway provider identifier is required.',
                'INVALID_GATEWAY_PROVIDER',
                422
            );
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $planId,
            $actorType,
            $actorId,
            $normalizedGateway,
            $idempotencyKey,
            $externalTransactionRef,
            $metadata,
        ): SubscriptionPayment {
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existing = SubscriptionPayment::query()
                    ->where('business_id', $businessId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    return $existing;
                }
            }

            $plan = Plan::query()->find($planId);
            if (! $plan || ! $plan->isPublic() || ! $plan->is_active) {
                throw new SubscriptionException(
                    'Selected public plan is not available for purchase.',
                    'PLAN_NOT_ELIGIBLE',
                    422
                );
            }

            $payment = SubscriptionPayment::create([
                'business_id' => $businessId,
                'plan_id' => $plan->id,
                'business_subscription_id' => null,
                'payment_type' => SubscriptionPayment::TYPE_PUBLIC_PURCHASE,
                'amount_paise' => (int) $plan->price_paise,
                'currency' => (string) $plan->currency,
                'gateway_provider' => $normalizedGateway,
                'payment_reference' => $externalTransactionRef,
                'idempotency_key' => $idempotencyKey,
                'status' => SubscriptionPayment::STATUS_INITIATED,
                'metadata' => $metadata,
            ]);

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: null,
                toStatus: SubscriptionPayment::STATUS_INITIATED,
                actorType: $actorType,
                actorId: $actorId,
                externalReference: $externalTransactionRef,
                reason: 'Public plan checkout initiated',
                payload: [
                    'plan_id' => $plan->id,
                    'plan_code' => $plan->code,
                    'gateway_provider' => $normalizedGateway,
                ],
                occurredAtUtc: $nowUtc,
            );

            return $payment;
        }, $atUtc);
    }

    /**
     * Record a failed payment attempt. Guaranteed to create ZERO entitlement rows.
     */
    public function recordPaymentFailure(
        string $businessId,
        string $paymentId,
        string $failureReason,
        string $actorType = 'GATEWAY',
        ?string $actorId = null,
        ?string $externalReference = null,
        ?CarbonImmutable $atUtc = null,
    ): SubscriptionPayment {
        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $paymentId,
            $failureReason,
            $actorType,
            $actorId,
            $externalReference,
        ): SubscriptionPayment {
            $payment = SubscriptionPayment::query()
                ->where('id', $paymentId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw new SubscriptionException('Payment record not found.', 'PAYMENT_NOT_FOUND', 404);
            }

            $currentStatus = strtoupper((string) $payment->status);
            if ($currentStatus === SubscriptionPayment::STATUS_FAILED) {
                return $payment;
            }

            if ($currentStatus !== SubscriptionPayment::STATUS_INITIATED) {
                throw new SubscriptionException(
                    'Only initiated payments can transition to FAILED.',
                    'INVALID_TRANSITION',
                    409
                );
            }

            $payment->status = SubscriptionPayment::STATUS_FAILED;
            $payment->failure_reason = $failureReason;
            $payment->payment_reference = $externalReference ?? $payment->payment_reference;
            $payment->save();

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: $currentStatus,
                toStatus: SubscriptionPayment::STATUS_FAILED,
                actorType: $actorType,
                actorId: $actorId,
                externalReference: $externalReference,
                reason: $failureReason,
                occurredAtUtc: $nowUtc,
            );

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'PAYMENT_FAILED_NO_ENTITLEMENT',
                actorType: $actorType,
                actorId: $actorId,
                paymentId: (string) $payment->id,
                reason: $failureReason,
                previousState: ['status' => $currentStatus],
                newState: ['status' => SubscriptionPayment::STATUS_FAILED, 'entitlement_created' => false],
                occurredAtUtc: $nowUtc,
            );

            return $payment;
        }, $atUtc);
    }

    /**
     * Verify a payment and create/activate the corresponding entitlement idempotently.
     *
     * @return array{payment: SubscriptionPayment, subscription: BusinessSubscription}
     */
    public function verifyPaymentAndCreateEntitlement(
        string $businessId,
        string $paymentId,
        string $actorType,
        string $actorId,
        string $paymentReference,
        ?CarbonImmutable $atUtc = null,
    ): array {
        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $paymentId,
            $actorType,
            $actorId,
            $paymentReference,
        ): array {
            $payment = SubscriptionPayment::query()
                ->where('id', $paymentId)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw new SubscriptionException('Payment record not found.', 'PAYMENT_NOT_FOUND', 404);
            }

            $currentStatus = strtoupper((string) $payment->status);

            // Idempotent callback handling: already verified payments return existing entitlement.
            if ($currentStatus === SubscriptionPayment::STATUS_VERIFIED) {
                $existingSub = $payment->business_subscription_id
                    ? BusinessSubscription::query()->find($payment->business_subscription_id)
                    : null;

                if (! $existingSub) {
                    throw new SubscriptionException(
                        'Verified payment is missing linked subscription entitlement.',
                        'ENTITLEMENT_LINK_MISSING',
                        500
                    );
                }

                return ['payment' => $payment, 'subscription' => $existingSub];
            }

            if ($currentStatus !== SubscriptionPayment::STATUS_INITIATED) {
                throw new SubscriptionException(
                    "Payment in status '{$currentStatus}' cannot be verified.",
                    'INVALID_TRANSITION',
                    409
                );
            }

            $normalizedRef = trim($paymentReference);
            if ($normalizedRef !== '' && strtoupper($normalizedRef) !== 'RECONCILED_PAID') {
                $duplicateRefExists = SubscriptionPayment::query()
                    ->where('id', '!=', $payment->id)
                    ->where('payment_reference', $normalizedRef)
                    ->whereIn('status', [
                        SubscriptionPayment::STATUS_VERIFIED,
                        SubscriptionPayment::STATUS_REFUND_REQUESTED,
                        SubscriptionPayment::STATUS_REFUND_PROCESSING,
                        SubscriptionPayment::STATUS_REFUNDED,
                    ])
                    ->exists();
                if ($duplicateRefExists) {
                    throw new SubscriptionException(
                        "Payment reference '{$normalizedRef}' has already been used for another verified payment.",
                        'DUPLICATE_PAYMENT_REFERENCE',
                        409
                    );
                }
            }

            $plan = Plan::query()->find($payment->plan_id);
            if (! $plan) {
                throw new SubscriptionException('Associated plan no longer exists.', 'PLAN_NOT_FOUND', 404);
            }

            if (strtoupper((string) $payment->payment_type) === SubscriptionPayment::TYPE_PRIVATE_MANUAL
                && strtoupper($actorType) !== SubscriptionAuditLog::ACTOR_SUPERUSER) {
                throw new SubscriptionException(
                    'Private plan payment verification requires an authorized SuperUser administrator.',
                    'PRIVATE_AUTH_REQUIRED',
                    403
                );
            }

            if ($plan->isPrivate()) {
                $subscription = $this->resolveOrCreatePrivateSubscriptionLocked(
                    $businessId,
                    $plan,
                    $payment,
                    $actorId,
                    $nowUtc
                );
            } else {
                $subscription = $this->createPublicEntitlementFromPlanLocked(
                    $businessId,
                    $plan,
                    $actorType,
                    $actorId,
                    $payment->idempotency_key ? 'sub_'.$payment->idempotency_key : null,
                    $nowUtc
                );
            }

            $payment->business_subscription_id = (string) $subscription->id;
            $payment->status = SubscriptionPayment::STATUS_VERIFIED;
            $payment->payment_reference = $paymentReference;
            $payment->verified_by = $actorId;
            $payment->verified_at = $nowUtc;
            $payment->paid_at = $payment->paid_at ?? $nowUtc;
            $payment->save();

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: $currentStatus,
                toStatus: SubscriptionPayment::STATUS_VERIFIED,
                actorType: $actorType,
                actorId: $actorId,
                externalReference: $paymentReference,
                reason: 'Payment verified and linked to entitlement',
                payload: ['business_subscription_id' => (string) $subscription->id],
                occurredAtUtc: $nowUtc,
            );

            if ($plan->isPrivate()) {
                $subscription = $this->lifecycle->activatePrivateSubscriptionLocked(
                    $businessId,
                    $subscription,
                    $actorId,
                    'Activated upon administrative payment verification',
                    $nowUtc
                );
            }

            return [
                'payment' => $payment->fresh(),
                'subscription' => $subscription->fresh(['featureSnapshots', 'limitSnapshots']),
            ];
        }, $atUtc);
    }

    /**
     * Convenience atomic public purchase + verified payment + entitlement creation.
     *
     * @return array{payment: SubscriptionPayment, subscription: BusinessSubscription}
     */
    public function purchasePublicPlan(
        string $businessId,
        int $planId,
        string $actorType,
        string $actorId,
        string $paymentReference,
        string $gatewayProvider = SubscriptionPayment::GATEWAY_PAYTM,
        ?string $idempotencyKey = null,
        ?CarbonImmutable $atUtc = null,
    ): array {
        $payment = $this->initiatePublicPurchase(
            businessId: $businessId,
            planId: $planId,
            actorType: $actorType,
            actorId: $actorId,
            gatewayProvider: $gatewayProvider,
            idempotencyKey: $idempotencyKey,
            externalTransactionRef: $paymentReference,
            atUtc: $atUtc,
        );

        return $this->verifyPaymentAndCreateEntitlement(
            businessId: $businessId,
            paymentId: (string) $payment->id,
            actorType: $actorType,
            actorId: $actorId,
            paymentReference: $paymentReference,
            atUtc: $atUtc,
        );
    }

    /**
     * Assign a business-specific private plan in PENDING_PAYMENT state prior to admin verification.
     */
    public function assignPrivatePlan(
        string $businessId,
        int $planId,
        string $adminActorId,
        ?string $reason = null,
        ?string $idempotencyKey = null,
        ?CarbonImmutable $atUtc = null,
    ): BusinessSubscription {
        if (trim($adminActorId) === '') {
            throw new SubscriptionException('Assigning a private plan requires an administrator ID.', 'ADMIN_ACTOR_REQUIRED', 403);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $planId,
            $adminActorId,
            $reason,
            $idempotencyKey,
        ): BusinessSubscription {
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existing = BusinessSubscription::query()
                    ->where('business_id', $businessId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    return $existing;
                }
            }

            $plan = Plan::query()->find($planId);
            if (! $plan || ! $plan->isPrivate() || ! $plan->is_active) {
                throw new SubscriptionException('Private plan not found or inactive.', 'PLAN_NOT_ELIGIBLE', 422);
            }

            if ((string) $plan->target_business_id !== $businessId) {
                throw new SubscriptionException(
                    'Private plan belongs to a different business.',
                    'PRIVATE_PLAN_MISMATCH',
                    403
                );
            }

            $subscription = $this->snapshots->createEntitlementFromPlan(
                businessId: $businessId,
                plan: $plan,
                status: BusinessSubscription::STATUS_PENDING_PAYMENT,
                sourceChannel: BusinessSubscription::SOURCE_SUPERUSER_ADMIN,
                nowUtc: $nowUtc,
                idempotencyKey: $idempotencyKey,
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
            );

            $this->ledger->recordAudit(
                businessId: $businessId,
                eventType: 'PRIVATE_PLAN_ASSIGNED',
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                businessSubscriptionId: (string) $subscription->id,
                reason: $reason ?? 'Private plan assigned awaiting payment verification',
                newState: [
                    'status' => BusinessSubscription::STATUS_PENDING_PAYMENT,
                    'plan_code' => $plan->code,
                    'queue_sequence' => (int) $subscription->queue_sequence,
                ],
                occurredAtUtc: $nowUtc,
            );

            return $subscription;
        }, $atUtc);
    }

    /**
     * Administratively record verified manual payment and activate a private plan (D1 pause applied).
     *
     * @return array{payment: SubscriptionPayment, subscription: BusinessSubscription}
     */
    public function verifyAndActivatePrivatePlan(
        string $businessId,
        int $planId,
        string $adminActorId,
        string $paymentReference,
        ?string $privateSubscriptionId = null,
        ?string $reason = null,
        ?string $idempotencyKey = null,
        ?CarbonImmutable $atUtc = null,
    ): array {
        if (trim($adminActorId) === '') {
            throw new SubscriptionException('Private plan activation requires an administrator ID.', 'ADMIN_ACTOR_REQUIRED', 403);
        }
        $normalizedPaymentReference = trim($paymentReference);
        if ($normalizedPaymentReference === '') {
            throw new SubscriptionException('Private plan payment requires a payment reference.', 'PAYMENT_REFERENCE_REQUIRED', 422);
        }

        return $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use (
            $businessId,
            $planId,
            $adminActorId,
            $normalizedPaymentReference,
            $privateSubscriptionId,
            $reason,
            $idempotencyKey,
        ): array {
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existingPayment = SubscriptionPayment::query()
                    ->where('business_id', $businessId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingPayment && $existingPayment->business_subscription_id !== null) {
                    if ((string) $existingPayment->payment_reference !== $normalizedPaymentReference) {
                        throw new SubscriptionException(
                            'The idempotency key is already bound to a different private payment reference.',
                            'IDEMPOTENCY_REFERENCE_CONFLICT',
                            409,
                        );
                    }
                    $existingSub = BusinessSubscription::query()->find($existingPayment->business_subscription_id);
                    if ($existingSub) {
                        return ['payment' => $existingPayment, 'subscription' => $existingSub];
                    }
                }
            }

            $duplicateReference = SubscriptionPayment::query()
                ->where('business_id', $businessId)
                ->where('gateway_provider', 'SUPERUSER_MANUAL')
                ->where('payment_reference', $normalizedPaymentReference)
                ->where('status', SubscriptionPayment::STATUS_VERIFIED)
                ->exists();
            if ($duplicateReference) {
                throw new SubscriptionException(
                    'This private payment reference is already verified for this business.',
                    'DUPLICATE_PRIVATE_PAYMENT_REFERENCE',
                    409,
                );
            }

            $plan = Plan::query()->find($planId);
            if (! $plan || ! $plan->isPrivate() || ! $plan->is_active) {
                throw new SubscriptionException('Private plan not found or inactive.', 'PLAN_NOT_ELIGIBLE', 422);
            }

            if ((string) $plan->target_business_id !== $businessId) {
                throw new SubscriptionException('Private plan belongs to a different business.', 'PRIVATE_PLAN_MISMATCH', 403);
            }

            $subscription = null;
            if ($privateSubscriptionId !== null) {
                $subscription = BusinessSubscription::query()
                    ->where('id', $privateSubscriptionId)
                    ->where('business_id', $businessId)
                    ->lockForUpdate()
                    ->first();
                if (! $subscription || ! $subscription->isPrivateSnapshot()) {
                    throw new SubscriptionException('Assigned private subscription not found.', 'PRIVATE_SUBSCRIPTION_NOT_FOUND', 404);
                }
            } else {
                $subscription = $this->snapshots->createEntitlementFromPlan(
                    businessId: $businessId,
                    plan: $plan,
                    status: BusinessSubscription::STATUS_PENDING_PAYMENT,
                    sourceChannel: BusinessSubscription::SOURCE_SUPERUSER_ADMIN,
                    nowUtc: $nowUtc,
                    idempotencyKey: $idempotencyKey ? 'sub_'.$idempotencyKey : null,
                    actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                    actorId: $adminActorId,
                );
            }

            $payment = SubscriptionPayment::create([
                'business_id' => $businessId,
                'plan_id' => $plan->id,
                'business_subscription_id' => (string) $subscription->id,
                'payment_type' => SubscriptionPayment::TYPE_PRIVATE_MANUAL,
                'amount_paise' => (int) $plan->price_paise,
                'currency' => (string) $plan->currency,
                'gateway_provider' => 'SUPERUSER_MANUAL',
                'payment_reference' => $normalizedPaymentReference,
                'idempotency_key' => $idempotencyKey,
                'status' => SubscriptionPayment::STATUS_VERIFIED,
                'verified_by' => $adminActorId,
                'verified_at' => $nowUtc,
                'paid_at' => $nowUtc,
            ]);

            $this->ledger->recordPaymentEvent(
                payment: $payment,
                fromStatus: null,
                toStatus: SubscriptionPayment::STATUS_VERIFIED,
                actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                actorId: $adminActorId,
                externalReference: $normalizedPaymentReference,
                reason: $reason ?? 'Private plan payment verified by administrator',
                payload: ['business_subscription_id' => (string) $subscription->id],
                occurredAtUtc: $nowUtc,
            );

            $activated = $this->lifecycle->activatePrivateSubscriptionLocked(
                $businessId,
                $subscription,
                $adminActorId,
                $reason ?? 'Activated upon administrative payment verification',
                $nowUtc
            );

            return [
                'payment' => $payment->fresh(),
                'subscription' => $activated,
            ];
        }, $atUtc);
    }

    private function createPublicEntitlementFromPlanLocked(
        string $businessId,
        Plan $plan,
        string $actorType,
        string $actorId,
        ?string $subIdempotencyKey,
        CarbonImmutable $nowUtc,
    ): BusinessSubscription {
        if ($subIdempotencyKey !== null) {
            $existing = BusinessSubscription::query()
                ->where('business_id', $businessId)
                ->where('idempotency_key', $subIdempotencyKey)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        // Settle any overdue active subscription first.
        $this->lifecycle->processNaturalExpiryLocked($businessId, $nowUtc);

        $active = BusinessSubscription::query()
            ->where('active_business_id', $businessId)
            ->lockForUpdate()
            ->first();

        $status = BusinessSubscription::STATUS_ACTIVE;
        $pausedById = null;

        if ($active) {
            $status = $active->isPrivateSnapshot()
                ? BusinessSubscription::STATUS_PAUSED
                : BusinessSubscription::STATUS_UNUSED;
            $pausedById = $active->isPrivateSnapshot() ? (string) $active->id : null;
        }

        $subscription = $this->snapshots->createEntitlementFromPlan(
            businessId: $businessId,
            plan: $plan,
            status: $status,
            sourceChannel: BusinessSubscription::SOURCE_ONLINE_CUSTOMER,
            nowUtc: $nowUtc,
            idempotencyKey: $subIdempotencyKey,
            actorType: $actorType,
            actorId: $actorId,
            pausedBySubscriptionId: $pausedById,
        );

        $this->ledger->recordAudit(
            businessId: $businessId,
            eventType: $status === BusinessSubscription::STATUS_ACTIVE
                ? 'PUBLIC_SUBSCRIPTION_PURCHASED_AND_ACTIVATED'
                : 'PUBLIC_SUBSCRIPTION_QUEUED',
            actorType: $actorType,
            actorId: $actorId,
            businessSubscriptionId: (string) $subscription->id,
            relatedSubscriptionId: $pausedById,
            reason: $status === BusinessSubscription::STATUS_PAUSED
                ? 'Public subscription queued as PAUSED during active private plan'
                : ($status === BusinessSubscription::STATUS_UNUSED ? 'Public subscription added to unused queue' : 'Public subscription purchased and activated immediately'),
            newState: [
                'status' => $subscription->status,
                'plan_code' => $subscription->plan_code_snapshot,
                'queue_sequence' => (int) $subscription->queue_sequence,
                'expires_at' => $subscription->expires_at?->toIso8601String(),
            ],
            occurredAtUtc: $nowUtc,
        );

        return $subscription;
    }

    private function resolveOrCreatePrivateSubscriptionLocked(
        string $businessId,
        Plan $plan,
        SubscriptionPayment $payment,
        string $adminActorId,
        CarbonImmutable $nowUtc,
    ): BusinessSubscription {
        if ($payment->business_subscription_id !== null) {
            $existing = BusinessSubscription::query()
                ->where('id', $payment->business_subscription_id)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        return $this->snapshots->createEntitlementFromPlan(
            businessId: $businessId,
            plan: $plan,
            status: BusinessSubscription::STATUS_PENDING_PAYMENT,
            sourceChannel: BusinessSubscription::SOURCE_SUPERUSER_ADMIN,
            nowUtc: $nowUtc,
            idempotencyKey: $payment->idempotency_key ? 'sub_'.$payment->idempotency_key : null,
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: $adminActorId,
        );
    }
}
