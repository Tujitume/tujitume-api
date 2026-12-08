<?php

namespace App\Models\Capital;

use App\Models\Auth\Role;
use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CapitalProfile extends Model
{
    use HasFactory, \App\Models\Concerns\NormalizesOptions;

    /** Option fields stored in their one canonical form (config/options.php, NormalizesOptions). */
    protected array $optionFields = ['org_type' => 'capital_org_types', 'inv_range' => 'investment_ranges', 'turnover_range' => 'turnover_ranges', 'startup_stage' => 'business_stages', 'sectors' => 'sectors', 'social_impact_areas' => 'impact_areas'];
    protected $guarded = [];

    protected $casts = [
        'regions' => 'array',
        'startup_stage' => 'array',
        'eng_prefer' => 'array',
        'inv_range' => 'array',
        'turnover_range' => 'array',
        'sectors' => 'array',
        'social_impact_areas' => 'array',
    ];

    protected $appends = ['investment_guidelines_url'];

    /** A link to open the investment guidelines file (signed s3 link) */
    public function getInvestmentGuidelinesUrlAttribute(): ?string
    {
        return \App\Service\Capital\CapitalFiles::url($this->investment_guidelines);
    }

    public function user(){
        return $this->belongsTo(User::class,'user_id', 'id');
    }

    public function role(){
        return $this->belongsTo(Role::class,'role_id', 'id');
    }
}
