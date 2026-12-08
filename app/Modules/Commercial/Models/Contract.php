<?php

namespace App\Modules\Commercial\Models;

use App\Models\Organizations\Organization;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Contract extends Model
{
    public const CONTROLS = ['hard_stop', 'admin_approval', 'auto_recharge', 'capped_payg'];

    protected $table = 'commercial_contracts';

    protected $guarded = [];

    protected $casts = [
        'auto_recharge' => 'array', 'credit_terms' => 'array', 'commitment' => 'array', 'factors_snapshot' => 'array', 'signed_meta' => 'array',
        'start_date' => 'date', 'end_date' => 'date', 'pilot_end_date' => 'date', 'discount_expiry_date' => 'date', 'review_due_at' => 'date',
        'next_invoice_date' => 'date', 'signed_at' => 'datetime', 'launched_at' => 'datetime',
        'subscription_minor' => 'integer', 'pilot_subscription_minor' => 'integer', 'implementation_fee_minor' => 'integer', 'monthly_cap_minor' => 'integer',
    ];

    public function organization(): BelongsTo { return $this->belongsTo(Organization::class, 'organization_id'); }
    public function proposal(): BelongsTo { return $this->belongsTo(Proposal::class, 'proposal_id'); }
    public function balance(): HasOne { return $this->hasOne(Balance::class, 'contract_id'); }
    public function allotments(): HasMany { return $this->hasMany(Allotment::class, 'contract_id'); }
    public function bundleOptions(): HasMany { return $this->hasMany(BundleOption::class, 'contract_id'); }
    public function invoices(): HasMany { return $this->hasMany(Invoice::class, 'contract_id'); }

    /** The subscription price that applies on a date: the pilot price until (and including) the discount expiry, then normal. Never auto-extended. */
    public function subscriptionMinorOn(CarbonInterface $date): int
    {
        if ($this->pilot_subscription_minor !== null && $this->discount_expiry_date && $date->toDateString() <= $this->discount_expiry_date->toDateString()) {
            return (int) $this->pilot_subscription_minor;
        }

        return (int) $this->subscription_minor;
    }

    public function discountActiveOn(CarbonInterface $date): bool
    {
        return $this->subscriptionMinorOn($date) !== (int) $this->subscription_minor;
    }

    /** An unpaid invoice past its due date (bundles are optional purchases and never count). */
    public function hasOverdueInvoice(): bool
    {
        return Invoice::where('contract_id', $this->id)->whereIn('status', ['issued', 'overdue'])->where('kind', '!=', 'bundle')
            ->whereDate('due_date', '<', now()->toDateString())->whereColumn('amount_paid_minor', '<', 'total_minor')->exists();
    }

    /** The first invoice is issued and not paid yet: only the starter credits can be used. */
    public function awaitsFirstPayment(): bool
    {
        return Invoice::where('contract_id', $this->id)->where('kind', 'first')->whereIn('status', ['issued', 'overdue'])
            ->whereColumn('amount_paid_minor', '<', 'total_minor')->exists();
    }

    /** Chosen by the customer when accepting: a 7-day trial with starter credits (default), or pay the first invoice first (no credits until paid). */
    public function startsWithTrial(): bool
    {
        return ($this->signed_meta['first_payment'] ?? 'trial') !== 'pay_now';
    }

    public function includedCreditsPerPeriod(): string
    {
        return (string) ($this->credit_terms['included_credits_per_period'] ?? '0');
    }
}
