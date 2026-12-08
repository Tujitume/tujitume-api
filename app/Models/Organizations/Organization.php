<?php

namespace App\Models\Organizations;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Kyc\KycVerification;
use App\Models\ProgramIndustry;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Organization extends Model
{
    use HasFactory, \App\Models\Concerns\NormalizesOptions;

    /** Option fields stored in their one canonical form (config/options.php, NormalizesOptions). */
    protected array $optionFields = ['organization_type' => 'organization_types', 'legal_structure' => 'legal_structures'];

    protected static function newFactory()
    {
        return \Database\Factories\OrganizationFactory::new();
    }

    protected $fillable = [
        'owner_user_id', 'name', 'display_name', 'legal_name', 'organization_type',
        'year_established', 'description', 'email', 'phone', 'website', 'country',
        'region', 'city', 'program_industry_id', 'focus_sectors',
        'operating_countries', 'target_regions', 'financial_year_start_month',
        'lipr_wallet', 'stripe_account_id', 'status',
        'trading_name',
        'registration_number',
        'registration_date',
        'registration_country',
        'legal_structure',
        'sector',
        'sub_sector',
        'physical_address',
        'social_media_url',
        'ai_data_ack_at', 'ai_data_ack_by', 'ai_data_ack_provider',
        // A 7-day trial account's organization (demo request approved in the admin); deleted when the trial ends
        'is_trial', 'trial_expires_at',
    ];

    protected $casts = [
        'is_trial' => 'boolean',
        'trial_expires_at' => 'datetime',
        'focus_sectors' => 'array',
        'operating_countries' => 'array',
        'target_regions' => 'array',
        'ai_data_ack_at' => 'datetime',
    ];

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id', 'id');
    }

    public function workspaces()
    {
        return $this->hasMany(Workspace::class, 'organization_id', 'id');
    }

    public function userRoles()
    {
        return $this->hasMany(OrganizationUserRole::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'organization_user_roles')
            ->withPivot('role_id')
            ->withTimestamps();
    }

    public function programIndustry()
    {
        return $this->belongsTo(ProgramIndustry::class, 'program_industry_id');
    }

    public function kycVerification()
    {
        return $this->hasOne(KycVerification::class, 'organization_id');
    }
}
