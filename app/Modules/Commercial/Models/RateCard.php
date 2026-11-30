<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RateCard extends Model
{
    protected $table = 'commercial_credit_rate_cards';

    protected $guarded = [];

    protected $casts = ['activated_at' => 'datetime'];

    public function lines(): HasMany { return $this->hasMany(RateLine::class, 'rate_card_id'); }

    public function creditsPerUnit(string $actionType): ?string
    {
        return $this->lines->firstWhere('action_type', $actionType)?->credits_per_unit;
    }
}
