<?php

namespace App\Modules\Trainers\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An organization's trainer or facilitator (Phase 5). internal: a team member; external: a service provider account
 * (user type 3). The record is never a source of access (D-017): access comes from roles in the access engine.
 * organization_id places it for the access engine (Anchors); created_by is who added it ("own" scope).
 */
class Trainer extends Model
{
    use SoftDeletes;

    public const KINDS = ['internal', 'external'];

    public const STATUSES = ['invited', 'active', 'inactive', 'declined'];

    protected $guarded = ['id'];

    protected $hidden = ['invite_token_hash'];

    protected $casts = [
        'invite_expires_at' => 'datetime',
        'accepted_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function topics(): HasMany
    {
        return $this->hasMany(TrainerTopic::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(TrainerAssignment::class);
    }

    public function slots(): HasMany
    {
        return $this->hasMany(TrainerAvailabilitySlot::class)->orderBy('weekday')->orderBy('starts_at');
    }

    public function exceptions(): HasMany
    {
        return $this->hasMany(TrainerAvailabilityException::class)->orderBy('date');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(TrainerMaterial::class);
    }

    public function deliverables(): HasMany
    {
        return $this->hasMany(TrainerDeliverable::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(TrainerContract::class);
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(TrainerRating::class);
    }

    /** The trainer's name: their account's, else the name given in the invitation, else the email */
    public function displayName(): string
    {
        $user = $this->user;
        if ($user) {
            $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));

            return $name !== '' ? $name : (string) ($user->display_name ?: $user->email);
        }

        return (string) ($this->invite_name ?: $this->invite_email);
    }

    public function isPendingInvite(): bool
    {
        return $this->status === 'invited';
    }
}
