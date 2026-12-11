<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPayment extends Model
{
    use HasUuids;
    use UsesUtcTimestamps;

    public const TYPE_PUBLIC_PURCHASE = 'PUBLIC_PURCHASE';

    public const TYPE_PRIVATE_MANUAL = 'PRIVATE_MANUAL';

    public const TYPE_ADJUSTMENT = 'ADJUSTMENT';

    public const STATUS_INITIATED = 'INITIATED';

    public const STATUS_VERIFIED = 'VERIFIED';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_REFUND_REQUESTED = 'REFUND_REQUESTED';

    public const STATUS_REFUND_PROCESSING = 'REFUND_PROCESSING';

    public const STATUS_REFUND_FAILED = 'REFUND_FAILED';

    public const STATUS_REFUNDED = 'REFUNDED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const GATEWAY_PAYTM = 'PAYTM';

    public const GATEWAY_RAZORPAY = 'RAZORPAY';

    public const GATEWAY_SUPERUSER_MANUAL = 'SUPERUSER_MANUAL';

    protected $table = 'subscription_payments';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'business_id',
        'plan_id',
        'business_subscription_id',
        'payment_type',
        'amount_paise',
        'currency',
        'gateway_provider',
        'payment_reference',
        'idempotency_key',
        'status',
        'failure_reason',
        'verified_by',
        'verified_at',
        'paid_at',
        'refunded_at',
        'refund_reference',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'amount_paise' => 'integer',
            'verified_at' => UtcDateTime::class,
            'paid_at' => UtcDateTime::class,
            'refunded_at' => UtcDateTime::class,
            'metadata' => 'array',
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BusinessSubscription::class, 'business_subscription_id', 'id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionPaymentEvent::class, 'payment_id', 'id')->orderBy('id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(SubscriptionPaymentAttempt::class, 'subscription_payment_id', 'id')->orderBy('attempt_number');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(SubscriptionAuditLog::class, 'payment_id', 'id')->orderBy('id');
    }
}
