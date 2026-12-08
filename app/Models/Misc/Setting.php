<?php

namespace App\Models\Misc;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use HasFactory;
    protected $guarded = [];

    /** The platform fee when no tujitume_fee setting is saved: the seeded value (PlatformSettingSeeder). */
    public const DEFAULT_PLATFORM_FEE_PERCENT = 5.0;

    /**
     * Tujitume's platform fee in percent (5 = 5%), read in one place so checkout, wallet and controllers agree.
     * A missing or empty setting gives the default; it is never read as 0.
     */
    public static function platformFeePercent(): float
    {
        $value = static::where('key', 'tujitume_fee')->value('value');

        return is_numeric($value) ? (float) $value : self::DEFAULT_PLATFORM_FEE_PERCENT;
    }
}
