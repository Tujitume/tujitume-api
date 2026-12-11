<?php

namespace App\Models\Services;

use App\Models\Auth\User;
use App\Models\Shared\Like;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Services extends Model
{
    use HasFactory, \App\Models\Concerns\NormalizesOptions;
    protected $guarded = [];

    /** Option fields stored in their one canonical form (config/options.php, NormalizesOptions). */
    protected array $optionFields = ['legal_structure' => 'legal_structures', 'social_impact_areas' => 'impact_areas'];

    /**
     * Services of 7-day demo accounts are never seen outside their demo, and a demo sees only its own sample services
     * (DemoWorld): a real provider never gets a booking, a message or test money from a demo.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('demo_world', fn ($query) => \App\Service\Demo\DemoWorld::within($query, 'user_id', true));
    }

    /** The provider's private business details: only the provider's own service lists show them (makeVisible). */
    public const OWNER_ONLY = ['tax_pin', 'registration_number', 'physical_address', 'professional_licence'];

    protected $hidden = self::OWNER_ONLY;

    /** Hidden from public lists too: the provider's identity documents */
    public const LIST_HIDDEN = [...self::OWNER_ONLY, 'pin', 'identification', 'document'];

    protected $casts = [
        'social_impact_areas' => 'array',
        'business_sector_focus' => 'array',
    ];

    public function liked(){
        return $this->hasMany(Like::class, 'listing_id')
            ->where('type', 'service');
    }

    /** The milestone templates of this service (smilestones.listing_id is the service id). */
    public function milestones()
    {
        return $this->hasMany(Smilestones::class, 'listing_id', 'id');
    }

    public function owner(){
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

}
