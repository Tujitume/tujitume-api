<?php

namespace App\Modules\Trainers\Support;

use App\Modules\Trainers\Models\Trainer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The questions other modules ask about trainers (the Calendar module picks facilitators with it). Only active
 * trainers count: not invited, declined, inactive or removed.
 */
final class TrainerDirectory
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('trainers');
    }

    public static function isTrainer(int $userId, int $organizationId): bool
    {
        return self::ready() && Trainer::where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')->exists();
    }

    /**
     * The organization's active trainers, by name.
     *
     * @return Collection<int, array{id:int, user_id:int, name:string, kind:string, headline:?string}>
     */
    public static function trainersOf(int $organizationId): Collection
    {
        if (! self::ready()) {
            return collect();
        }

        return Trainer::where('organization_id', $organizationId)->where('status', 'active')->whereNotNull('user_id')->with('user')->get()
            ->map(fn (Trainer $t) => ['id' => (int) $t->id, 'user_id' => (int) $t->user_id, 'name' => $t->displayName(), 'kind' => $t->kind, 'headline' => $t->headline])
            ->sortBy(fn ($t) => strtolower($t['name']))->values();
    }

    public static function forget(): void
    {
        self::$ready = null;
    }
}
