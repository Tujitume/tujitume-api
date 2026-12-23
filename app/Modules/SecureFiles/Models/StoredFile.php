<?php

namespace App\Modules\SecureFiles\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One uploaded file (App\Modules\SecureFiles\SecureFiles::store). The bytes are on `disk` at `path`, which is never
 * sent to anyone: modules show toPublicArray() and open the file through SecureFiles::download or ::signedUrl.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property string $module
 * @property string $original_name
 * @property string $mime
 * @property string $extension
 * @property int $size
 * @property string $sha256
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $scanned_at
 * @property string|null $scan_result
 * @property int|null $uploaded_by
 * @property string $disk
 * @property string $path
 */
class StoredFile extends Model
{
    use SoftDeletes;

    public const PENDING = 'pending_scan';
    public const CLEAN = 'clean';
    public const INFECTED = 'infected';
    public const FAILED = 'failed';
    public const STATUSES = [self::PENDING, self::CLEAN, self::INFECTED, self::FAILED];

    protected $table = 'stored_files';

    protected $guarded = ['id'];

    protected $hidden = ['disk', 'path', 'sha256', 'scan_result'];

    protected $casts = [
        'organization_id' => 'integer',
        'size' => 'integer',
        'uploaded_by' => 'integer',
        'scanned_at' => 'datetime',
    ];

    /** The scan passed: the file may be opened */
    public function passedScan(): bool
    {
        return $this->status === self::CLEAN;
    }

    /** What a module may show about the file (never its path, disk or scan details) */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name' => $this->original_name,
            'mime' => $this->mime,
            'size' => (int) $this->size,
            'status' => $this->status,
            'scanned_at' => $this->scanned_at?->toJSON(),
        ];
    }
}
