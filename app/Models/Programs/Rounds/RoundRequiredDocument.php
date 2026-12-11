<?php

namespace App\Models\Programs\Rounds;

use App\Models\Auth\User;
use App\Models\Programs\ProgramApplication;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Traits\HasS3Files;

class RoundRequiredDocument extends Model
{
    use HasS3Files;

    // file_path_url: a signed, time-limited link to the file on S3
    protected function privateFileFields(): array
    {
        return ['file_path'];
    }

    protected $fillable = [
        'application_id',
        'round_id',
        'document_type',
        'file_path',
        'original_filename',
        'file_size',
        'mime_type',
        'verification_status',
        'verification_notes',
        'verified_at',
        'verified_by',
        'ai_verdict',
        'ai_reason',
        'ai_checked_at',
        'ai_file_hash',
        'required_documents',
        'uploaded_at'
    ];

    // The file hash only tells the AI check whether the file changed since it last looked
    protected $hidden = ['ai_file_hash'];

    protected $casts = [
        'file_size' => 'integer',
        'verified_at' => 'datetime',
        'ai_checked_at' => 'datetime',
        'required_documents' => 'array',
    ];

    /**
     * Get the application that owns the document
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(ProgramApplication::class, 'application_id');
    }

    /**
     * Get the round this document belongs to
     */
    public function round(): BelongsTo
    {
        return $this->belongsTo(ProgramRound::class, 'round_id');
    }

    /**
     * Get the user who verified the document
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Scope to get pending documents
     */
    public function scopePending($query)
    {
        return $query->where('verification_status', 'pending');
    }

    /**
     * Scope to get verified documents
     */
    public function scopeVerified($query)
    {
        return $query->where('verification_status', 'verified');
    }

    /**
     * Scope to get rejected documents
     */
    public function scopeRejected($query)
    {
        return $query->where('verification_status', 'rejected');
    }

    /**
     * Check if document is verified
     */
    public function isVerified(): bool
    {
        return $this->verification_status === 'verified';
    }

    /**
     * Mark document as verified
     */
    public function markAsVerified($userId = null, $notes = null): void
    {
        $this->update([
            'verification_status' => 'verified',
            'verified_at' => now(),
            'verified_by' => $userId ?? auth()->id(),
            'verification_notes' => $notes,
        ]);
    }

    /**
     * Mark document as rejected
     */
    public function markAsRejected($notes = null): void
    {
        $this->update([
            'verification_status' => 'rejected',
            'verification_notes' => $notes,
        ]);
    }
}
