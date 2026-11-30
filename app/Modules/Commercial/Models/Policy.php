<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class Policy extends Model
{
    protected $table = 'commercial_policies';

    protected $guarded = [];

    protected $casts = ['prepaid_factor' => 'decimal:4', 'payg_factor' => 'decimal:4', 'volume_factor_min' => 'decimal:4', 'volume_factor_max' => 'decimal:4', 'credit_value' => 'decimal:4', 'min_gross_margin_pct' => 'decimal:2', 'impl_target_margin_pct' => 'decimal:2', 'contingency_pct' => 'decimal:2', 'renewal_increase_threshold_pct' => 'decimal:2', 'renewal_decrease_threshold_pct' => 'decimal:2', 'min_subscription_minor' => 'array', 'alert_thresholds' => 'array', 'charge_policy' => 'array', 'activated_at' => 'datetime'];
}
