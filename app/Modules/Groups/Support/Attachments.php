<?php

namespace App\Modules\Groups\Support;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Groups\Events\GroupActivity;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupAttachment;
use App\Modules\Groups\Models\MessageGroupMessage;
use App\Modules\Groups\Models\MessageGroupSettings;
use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\SecureFiles;
use Illuminate\Http\UploadedFile;

/**
 * Files shared in groups, kept by SecureFiles (typed from their bytes, quarantined, virus-scanned, opened only when
 * clean). The organization chooses the families (images, videos, documents) and the size limit. With no scanner
 * configured (Q-17) uploads answer uploads_off, and text messages and links still work.
 */
final class Attachments
{
    public static function uploadsOn(): bool
    {
        return class_exists(SecureFiles::class) && SecureFiles::uploadsOn();
    }

    /** @return list<string> SecureFiles type groups the organization allows */
    public static function typesFor(MessageGroupSettings $settings): array
    {
        $types = [];
        foreach ($settings->kinds() as $kind) {
            $types = array_merge($types, (array) config('groups_module.kinds.'.$kind, []));
        }

        return array_values(array_unique($types));
    }

    public static function kindOf(?string $mime): string
    {
        $mime = (string) $mime;

        return str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : 'document');
    }

    /**
     * Takes the upload into quarantine for this group. Refusals (switched off, a type or size the organization does
     * not allow) are audited as group_attachment_blocked and answer 422.
     */
    public static function store(UploadedFile $file, MessageGroup $group, User $uploader): MessageGroupAttachment
    {
        $organizationId = (int) $group->organization_id;
        if (! self::uploadsOn()) {
            throw new AccessRefused('File uploads are switched off until virus scanning is set up. You can still send text and links.', 'uploads_off', 422, ['errors' => ['file' => ['File uploads are switched off.']]]);
        }
        $settings = MessageGroupSettings::for($organizationId);
        $types = self::typesFor($settings);
        if ($types === []) {
            throw new AccessRefused('Your organization does not allow files in groups.', 'file_type', 422, ['errors' => ['file' => ['Files are not allowed in groups.']]]);
        }

        try {
            $stored = SecureFiles::store($file, $organizationId, 'groups', $uploader, ['types' => $types, 'max_kb' => $settings->fileLimitMb() * 1024, 'field' => 'file']);
        } catch (AccessRefused $refused) {
            if (in_array($refused->reason, ['file_type', 'file_too_large'], true)) {
                AccessAudit::log($organizationId, $uploader, 'group_attachment_blocked', 'group_attachment', null, self::safeName($file->getClientOriginalName()), [
                    'reason' => ['old' => null, 'new' => $refused->reason],
                    'group' => ['old' => null, 'new' => $group->name],
                ]);
            }
            throw $refused;
        }

        $attachment = MessageGroupAttachment::create([
            'organization_id' => $organizationId,
            'group_id' => $group->id,
            'stored_file_id' => $stored->id,
            'uploaded_by' => $uploader->id,
            'kind' => self::kindOf($stored->mime),
            'name' => (string) $stored->original_name,
            'mime' => $stored->mime,
            'size' => (int) $stored->size,
            'status' => 'pending_scan', // the scan's result is applied below (audited, the uploader told when blocked)
        ]);
        AccessAudit::log($organizationId, $uploader, 'group_attachment_uploaded', 'group_attachment', (int) $attachment->id, $attachment->name, [
            'group' => ['old' => null, 'new' => $group->name],
            'kind' => ['old' => null, 'new' => $attachment->kind],
            'size' => ['old' => null, 'new' => (int) $attachment->size],
        ]);

        // A scan that already finished (sync queue) told us before the row existed: read its result now
        return self::refresh($attachment);
    }

    /** Copies the scan result from the stored file, and blocks the attachment when it is infected or failed */
    public static function refresh(MessageGroupAttachment $attachment): MessageGroupAttachment
    {
        $stored = $attachment->stored_file_id ? StoredFile::withTrashed()->find($attachment->stored_file_id) : null;
        if ($stored && $stored->status !== $attachment->status) {
            self::applyScan($attachment, (string) $stored->status);
        }

        return $attachment;
    }

    /** The scan finished: clean shows the file; infected or failed blocks it (audited, the uploader told) */
    public static function applyScan(MessageGroupAttachment $attachment, string $status): void
    {
        if (! in_array($status, MessageGroupAttachment::STATUSES, true) || $attachment->status === $status) {
            return;
        }
        $old = $attachment->status;
        $attachment->update(['status' => $status]);
        if ($attachment->message_id) {
            // Already sent: open conversations read the message again to show (or block) the file
            $parentId = MessageGroupMessage::whereKey($attachment->message_id)->value('parent_id');
            GroupActivity::send((int) $attachment->group_id, 'message_edited', (int) $attachment->message_id, $parentId ? (int) $parentId : null);
        }
        if (in_array($status, ['infected', 'failed'], true)) {
            $group = MessageGroup::withTrashed()->find($attachment->group_id);
            AccessAudit::log((int) $attachment->organization_id, null, 'group_attachment_blocked', 'group_attachment', (int) $attachment->id, $attachment->name, [
                'status' => ['old' => $old, 'new' => $status],
                'group' => ['old' => null, 'new' => $group?->name],
            ]);
            if ($group && $attachment->uploaded_by) {
                GroupNotifier::blocked((int) $attachment->uploaded_by, $group, (string) $attachment->name);
            }
        }
    }

    public static function storedFile(MessageGroupAttachment $attachment): ?StoredFile
    {
        return $attachment->stored_file_id ? StoredFile::find($attachment->stored_file_id) : null;
    }

    /** What a member sees: short-lived signed links only for clean files */
    public static function payload(MessageGroupAttachment $attachment): array
    {
        $url = null;
        $downloadUrl = null;
        if ($attachment->status === 'clean' && ($stored = self::storedFile($attachment))) {
            try {
                $url = SecureFiles::signedUrl($stored, 5, true);
                $downloadUrl = SecureFiles::signedUrl($stored, 5, false);
            } catch (\Throwable) {
                $url = $downloadUrl = null;
            }
        }

        return [
            'id' => (int) $attachment->id,
            'message_id' => $attachment->message_id ? (int) $attachment->message_id : null,
            'kind' => $attachment->kind,
            'name' => $attachment->name,
            'mime' => $attachment->mime,
            'size' => (int) $attachment->size,
            'status' => $attachment->status,
            'uploaded_by' => $attachment->uploaded_by ? (int) $attachment->uploaded_by : null,
            'url' => $url,
            'download_url' => $downloadUrl,
            'created_at' => $attachment->created_at?->toISOString(),
        ];
    }

    /** Deletes the bytes (SecureFiles keeps a soft-deleted row for its audit trail) and the attachment */
    public static function destroy(MessageGroupAttachment $attachment): void
    {
        $stored = self::storedFile($attachment);
        if ($stored) {
            SecureFiles::delete($stored);
        }
        $attachment->delete();
    }

    private static function safeName(?string $name): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $name));

        return \Illuminate\Support\Str::limit($name !== '' ? $name : 'file', 200, '');
    }
}
