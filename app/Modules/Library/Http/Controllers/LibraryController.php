<?php

namespace App\Modules\Library\Http\Controllers;

use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Library\Models\LibraryCategory;
use App\Modules\Library\Models\LibraryFolder;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Support\Audiences;
use App\Modules\Library\Support\LibraryAccess;
use Illuminate\Http\Request;

/**
 * Shared by the staff library controllers. Routes run behind program.module:library and access.gate (the route's
 * permission); each action checks it again on the record. Every record is looked up inside the person's own
 * organization: another organization's record is "not found".
 */
abstract class LibraryController extends AccessController
{
    protected function findItem(int $organizationId, $id, string $permission, array $with = []): LibraryItem
    {
        $item = is_numeric($id) ? LibraryItem::where('organization_id', $organizationId)->with($with)->find((int) $id) : null;
        if (! $item) {
            throw new AccessRefused('Library item not found in your organization.', 'not_found', 404);
        }
        $this->needOn(request(), $permission, $item);

        return $item;
    }

    /** The permission on this record (its program, cohort or creator), else 403 */
    protected function needOn(Request $request, string $permission, $record): void
    {
        if (! LibraryAccess::can($request->user(), $permission, $record)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }
    }

    protected function findFolder(int $organizationId, $id): LibraryFolder
    {
        $folder = is_numeric($id) ? LibraryFolder::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $folder) {
            throw new AccessRefused('Folder not found in your organization.', 'not_found', 404);
        }

        return $folder;
    }

    protected function findCategory(int $organizationId, $id): LibraryCategory
    {
        $category = is_numeric($id) ? LibraryCategory::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $category) {
            throw new AccessRefused('Category not found in your organization.', 'not_found', 404);
        }

        return $category;
    }

    protected function assertProgram(int $organizationId, ?int $programId): void
    {
        if ($programId !== null && ! Audiences::programBelongs($organizationId, $programId)) {
            throw new AccessRefused('Program not found in your organization.', 'not_found', 404);
        }
    }

    /**
     * Where an item goes: the program, cohort, folder and category must be the organization's; a cohort places it in
     * its program, a program folder in that program. Returns the placement fields to save.
     */
    protected function placement(int $organizationId, array $data, ?LibraryItem $current = null): array
    {
        $out = [];
        foreach (['program_id', 'cohort_id', 'folder_id', 'category_id'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = $data[$field] !== null && $data[$field] !== '' ? (int) $data[$field] : null;
            }
        }
        $program = array_key_exists('program_id', $out) ? $out['program_id'] : $current?->program_id;
        $cohort = array_key_exists('cohort_id', $out) ? $out['cohort_id'] : $current?->cohort_id;
        $folder = array_key_exists('folder_id', $out) ? $out['folder_id'] : $current?->folder_id;

        $this->assertProgram($organizationId, $program);
        if ($cohort !== null) {
            $found = CohortDirectory::find($organizationId, $cohort);
            if (! $found) {
                throw new AccessRefused('Cohort not found in your organization.', 'not_found', 404);
            }
            if ($program !== null && (int) $found->program_id !== $program) {
                throw new AccessRefused('This cohort belongs to another program.', 'invalid', 422, ['errors' => ['cohort_id' => ['This cohort belongs to another program.']]]);
            }
            $program = (int) $found->program_id;
            $out['program_id'] = $program;
        }
        if ($folder !== null && array_key_exists('folder_id', $out)) {
            $found = $this->findFolder($organizationId, $folder);
            if ($found->program_id !== null) {
                if ($program !== null && (int) $found->program_id !== $program) {
                    throw new AccessRefused('This folder belongs to another program.', 'invalid', 422, ['errors' => ['folder_id' => ['This folder belongs to another program.']]]);
                }
                $out['program_id'] = (int) $found->program_id;
            }
        }
        if (array_key_exists('category_id', $out) && $out['category_id'] !== null) {
            $this->findCategory($organizationId, $out['category_id']);
        }

        return $out;
    }

    /** Multipart forms send booleans as "true"/"false": read them as Laravel's boolean rule expects */
    protected function booleans(Request $request, array $fields): void
    {
        $merge = [];
        foreach ($fields as $field) {
            $value = $request->input($field);
            if ($value === 'true' || $value === 'false') {
                $merge[$field] = $value === 'true' ? 1 : 0;
            }
        }
        if ($merge) {
            $request->merge($merge);
        }
    }

    /**
     * Dates sent with a zone (2026-12-24T07:00:00Z, +03:00) are kept as that instant, in the server's zone: the
     * database column has no zone, so a raw "+03:00" would otherwise be stored three hours off.
     */
    protected function serverTimes(array $data): array
    {
        foreach (['publish_at', 'expires_at'] as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '') {
                $data[$key] = \Carbon\Carbon::parse($data[$key])->setTimezone(config('app.timezone'));
            }
        }

        return $data;
    }

    protected function assertDates($publishAt, $expiresAt): void
    {
        if ($publishAt && $expiresAt && \Carbon\Carbon::parse($expiresAt)->lte(\Carbon\Carbon::parse($publishAt))) {
            throw new AccessRefused('The expiry date must be after the publish date.', 'invalid_dates', 422, ['errors' => ['expires_at' => ['The expiry date must be after the publish date.']]]);
        }
    }
}
