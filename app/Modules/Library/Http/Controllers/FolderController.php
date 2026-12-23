<?php

namespace App\Modules\Library\Http\Controllers;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Library\Models\LibraryCategory;
use App\Modules\Library\Models\LibraryFolder;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Support\LibraryAccess;
use App\Modules\Library\Support\Payloads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Folders (a tree, optionally inside a program) and categories of the organization's library. */
class FolderController extends LibraryController
{
    private const MAX_DEPTH = 6;

    // ── Folders ────────────────────────────────────────────────────────────────────────────────────────

    /** GET library/folders */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $user = $request->user();
        $folders = LibraryFolder::where('organization_id', $organizationId)->orderBy('name')->get()
            ->filter(fn (LibraryFolder $f) => LibraryAccess::folderVisible($user, $f))->values();
        $counts = LibraryAccess::limit(LibraryItem::query()->where('organization_id', $organizationId)->whereNotNull('folder_id'), $user, 'library.view', $organizationId)
            ->selectRaw('folder_id, count(*) as c')->groupBy('folder_id')->pluck('c', 'folder_id')->all();

        return $this->ok('Folders.', ['items' => $folders->map(fn (LibraryFolder $f) => Payloads::folder($f, (int) ($counts[$f->id] ?? 0)))->all()]);
    }

    /** POST library/folders */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.create');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'parent_id' => ['nullable', 'integer'],
            'program_id' => ['nullable', 'integer'],
        ]);
        $parent = ! empty($data['parent_id']) ? $this->findFolder($organizationId, $data['parent_id']) : null;
        $program = isset($data['program_id']) ? (int) $data['program_id'] : null;
        if ($parent && $parent->program_id !== null) {
            if ($program !== null && $program !== (int) $parent->program_id) {
                throw new AccessRefused('A folder sits in its parent\'s program.', 'invalid', 422, ['errors' => ['program_id' => ['A folder sits in its parent\'s program.']]]);
            }
            $program = (int) $parent->program_id;
        }
        $this->assertProgram($organizationId, $program);
        $probe = new LibraryFolder(['organization_id' => $organizationId, 'program_id' => $program, 'created_by' => $request->user()->id]);
        // An organization-level folder needs the permission across the organization; a program folder, in that program
        if (! (AccessEngine::scopeOf($request->user(), 'library.create')['all'] || ($program !== null && LibraryAccess::can($request->user(), 'library.create', $probe)))) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'library.create']);
        }
        if ($parent && $this->depth($parent) >= self::MAX_DEPTH) {
            throw new AccessRefused('Folders go at most '.self::MAX_DEPTH.' levels deep.', 'too_deep', 422);
        }
        $this->assertNameFree($organizationId, $parent?->id, $data['name']);

        $folder = LibraryFolder::create([
            'organization_id' => $organizationId,
            'program_id' => $program,
            'parent_id' => $parent?->id,
            'name' => trim($data['name']),
            'description' => isset($data['description']) ? (trim($data['description']) ?: null) : null,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        AccessAudit::log($organizationId, $request->user(), 'library_folder_created', 'library_folder', (int) $folder->id, $folder->name, [
            'name' => ['old' => null, 'new' => $folder->name],
            'parent_id' => ['old' => null, 'new' => $folder->parent_id],
            'program_id' => ['old' => null, 'new' => $folder->program_id],
        ]);

        return $this->ok('Saved.', Payloads::folder($folder, 0), 201);
    }

    /** PATCH library/folders/{folder} { name?, description?, parent_id? } */
    public function update(Request $request, $folder)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.edit');
        $folder = $this->findFolder($organizationId, $folder);
        $this->assertFolderPermission($request, 'library.edit', $folder);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'parent_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $parentId = array_key_exists('parent_id', $data) ? ($data['parent_id'] ? (int) $data['parent_id'] : null) : $folder->parent_id;
        if (array_key_exists('parent_id', $data) && $parentId !== null) {
            $parent = $this->findFolder($organizationId, $parentId);
            if ((int) $parent->id === (int) $folder->id || in_array((int) $folder->id, $this->ancestors($parent), true)) {
                throw new AccessRefused('A folder cannot go inside itself.', 'folder_loop', 422, ['errors' => ['parent_id' => ['A folder cannot go inside itself.']]]);
            }
            if ($parent->program_id !== null && (int) $parent->program_id !== (int) $folder->program_id) {
                throw new AccessRefused('This folder belongs to another program.', 'invalid', 422, ['errors' => ['parent_id' => ['That folder belongs to another program.']]]);
            }
            if ($this->depth($parent) >= self::MAX_DEPTH) {
                throw new AccessRefused('Folders go at most '.self::MAX_DEPTH.' levels deep.', 'too_deep', 422);
            }
        }
        if (isset($data['name']) || array_key_exists('parent_id', $data)) {
            $this->assertNameFree($organizationId, $parentId, $data['name'] ?? $folder->name, (int) $folder->id);
        }

        $old = $folder->only(['name', 'description', 'parent_id']);
        $fill = ['parent_id' => $parentId, 'updated_by' => $request->user()->id];
        if (isset($data['name'])) {
            $fill['name'] = trim($data['name']);
        }
        if (array_key_exists('description', $data)) {
            $fill['description'] = trim((string) $data['description']) ?: null;
        }
        $folder->fill($fill)->save();
        $changes = AccessAudit::diff($old, $folder->only(['name', 'description', 'parent_id']));
        if ($changes) {
            AccessAudit::log($organizationId, $request->user(), 'library_folder_updated', 'library_folder', (int) $folder->id, $folder->name, $changes);
        }

        return $this->ok('Saved.', Payloads::folder($folder, LibraryItem::where('folder_id', $folder->id)->count()));
    }

    /** DELETE library/folders/{folder}: only an empty folder */
    public function destroy(Request $request, $folder)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.delete');
        $folder = $this->findFolder($organizationId, $folder);
        $this->assertFolderPermission($request, 'library.delete', $folder);
        if (LibraryItem::where('folder_id', $folder->id)->exists() || LibraryFolder::where('parent_id', $folder->id)->exists()) {
            throw new AccessRefused('Move or delete what is in this folder first.', 'folder_not_empty', 422);
        }
        $folder->delete();
        AccessAudit::log($organizationId, $request->user(), 'library_folder_deleted', 'library_folder', (int) $folder->id, $folder->name, [
            'name' => ['old' => $folder->name, 'new' => null],
        ]);

        return $this->ok('Deleted.', ['id' => (int) $folder->id]);
    }

    private function assertFolderPermission(Request $request, string $permission, LibraryFolder $folder): void
    {
        $ok = $folder->program_id === null ? AccessEngine::scopeOf($request->user(), $permission)['all'] || LibraryAccess::can($request->user(), $permission, $folder)
            : LibraryAccess::can($request->user(), $permission, $folder);
        if (! $ok) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }
    }

    private function assertNameFree(int $organizationId, ?int $parentId, string $name, ?int $except = null): void
    {
        $taken = LibraryFolder::where('organization_id', $organizationId)
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->get(['name'])->contains(fn ($f) => Str::lower($f->name) === Str::lower(trim($name)));
        if ($taken) {
            throw new AccessRefused('A folder with this name is already here.', 'name_taken', 422, ['errors' => ['name' => ['A folder with this name is already here.']]]);
        }
    }

    /** @return list<int> the folder's parents, up to the top */
    private function ancestors(LibraryFolder $folder): array
    {
        $ids = [];
        $current = $folder;
        while ($current && $current->parent_id && count($ids) < 50) {
            $ids[] = (int) $current->parent_id;
            $current = LibraryFolder::find($current->parent_id);
        }

        return $ids;
    }

    private function depth(LibraryFolder $folder): int
    {
        return count($this->ancestors($folder)) + 1;
    }

    // ── Categories ─────────────────────────────────────────────────────────────────────────────────────

    /** GET library/categories */
    public function categories(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $counts = LibraryAccess::limit(LibraryItem::query()->where('organization_id', $organizationId)->whereNotNull('category_id'), $request->user(), 'library.view', $organizationId)
            ->selectRaw('category_id, count(*) as c')->groupBy('category_id')->pluck('c', 'category_id')->all();

        return $this->ok('Categories.', ['items' => LibraryCategory::where('organization_id', $organizationId)->orderBy('name')->get()
            ->map(fn (LibraryCategory $c) => Payloads::category($c, (int) ($counts[$c->id] ?? 0)))->values()->all()]);
    }

    /** POST library/categories { name } */
    public function storeCategory(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.create');
        $this->needOrganizationWide($request, 'library.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $this->assertCategoryFree($organizationId, $data['name']);
        $category = LibraryCategory::create(['organization_id' => $organizationId, 'name' => trim($data['name']), 'created_by' => $request->user()->id]);
        AccessAudit::log($organizationId, $request->user(), 'library_category_created', 'library_category', (int) $category->id, $category->name, [
            'name' => ['old' => null, 'new' => $category->name],
        ]);

        return $this->ok('Saved.', Payloads::category($category, 0), 201);
    }

    /** PATCH library/categories/{category} { name } */
    public function updateCategory(Request $request, $category)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.edit');
        $this->needOrganizationWide($request, 'library.edit');
        $category = $this->findCategory($organizationId, $category);
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $this->assertCategoryFree($organizationId, $data['name'], (int) $category->id);
        $old = $category->name;
        $category->update(['name' => trim($data['name'])]);
        if ($old !== $category->name) {
            AccessAudit::log($organizationId, $request->user(), 'library_category_updated', 'library_category', (int) $category->id, $category->name, [
                'name' => ['old' => $old, 'new' => $category->name],
            ]);
        }

        return $this->ok('Saved.', Payloads::category($category, LibraryItem::where('category_id', $category->id)->count()));
    }

    /** DELETE library/categories/{category}: its items keep going, without a category */
    public function destroyCategory(Request $request, $category)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.delete');
        $this->needOrganizationWide($request, 'library.delete');
        $category = $this->findCategory($organizationId, $category);
        $moved = DB::transaction(function () use ($organizationId, $category, $request) {
            $moved = LibraryItem::withTrashed()->where('category_id', $category->id)->update(['category_id' => null]);
            $category->delete();
            AccessAudit::log($organizationId, $request->user(), 'library_category_deleted', 'library_category', (int) $category->id, $category->name, [
                'name' => ['old' => $category->name, 'new' => null],
                'items' => ['old' => $moved, 'new' => 0],
            ]);

            return $moved;
        });

        return $this->ok('Deleted.', ['items_updated' => $moved]);
    }

    /** Categories are the organization's: changing them needs the permission across the organization */
    private function needOrganizationWide(Request $request, string $permission): void
    {
        if (! AccessEngine::scopeOf($request->user(), $permission)['all']) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }
    }

    private function assertCategoryFree(int $organizationId, string $name, ?int $except = null): void
    {
        $taken = LibraryCategory::where('organization_id', $organizationId)->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->get(['name'])->contains(fn ($c) => Str::lower($c->name) === Str::lower(trim($name)));
        if ($taken) {
            throw new AccessRefused('A category with this name already exists.', 'name_taken', 422, ['errors' => ['name' => ['A category with this name already exists.']]]);
        }
    }
}
