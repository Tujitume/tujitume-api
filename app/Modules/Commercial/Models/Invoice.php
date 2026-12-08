<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Invoice extends Model
{
    protected $table = 'commercial_invoices';

    protected $guarded = [];

    protected $casts = [
        'fx_rate_snapshot' => 'decimal:8', 'period_start' => 'date', 'period_end' => 'date', 'issue_date' => 'date', 'due_date' => 'date', 'paid_at' => 'datetime', 'voided_at' => 'datetime',
        'subtotal_minor' => 'integer', 'tax_minor' => 'integer', 'total_minor' => 'integer', 'amount_paid_minor' => 'integer',
    ];

    protected static function booted(): void
    {
        // Issued invoices keep their numbers and amounts; only status / payment fields move.
        static::updating(function (Invoice $i) {
            if ($i->getOriginal('status') === 'draft') return;
            $locked = ['number', 'subtotal_minor', 'tax_minor', 'total_minor', 'currency', 'fx_rate_snapshot', 'issue_date', 'organization_id', 'contract_id'];
            if (array_intersect(array_keys($i->getDirty()), $locked)) throw new LogicException('An issued invoice cannot be changed; void it and issue a new one.');
        });
    }

    public function lines(): HasMany { return $this->hasMany(InvoiceLine::class, 'invoice_id')->orderBy('id'); }
    public function payments(): HasMany { return $this->hasMany(Payment::class, 'invoice_id')->orderByDesc('id'); }
    public function contract(): BelongsTo { return $this->belongsTo(Contract::class, 'contract_id'); }

    public function balanceDueMinor(): int { return max(0, (int) $this->total_minor - (int) $this->amount_paid_minor); }
    public function isPayable(): bool { return in_array($this->status, ['issued', 'overdue'], true) && $this->balanceDueMinor() > 0; }

    /** The emailed link to pay without signing in (customers with no account yet), made on first use */
    public function payUrl(): string
    {
        if (! $this->pay_token) $this->forceFill(['pay_token' => \Illuminate\Support\Str::random(48)])->save();

        return rtrim((string) config('app.app_url'), '/').'/invoice/'.$this->pay_token;
    }
}
