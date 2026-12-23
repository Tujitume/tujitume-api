<?php

namespace App\Modules\Access\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Models\AccessRoleProfileField;
use App\Modules\Access\Models\MemberProfile;
use App\Modules\Access\Models\MemberProfileValue;
use App\Modules\Access\Safeguards;
use App\Modules\Access\SystemRoles;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Member profiles (Phase 10A): every team member's biography and expertise tags, and the extra fields the roles they
 * hold define ("Expertise topics" for Trainers). Fields are defined on a role: a custom role's fields belong to its
 * organization; a system role's fields are set by each organization for itself. Values are plain rows, one per list
 * item (D-007). A required field without a value shows as "to complete" and never blocks anything. Removing a field
 * keeps its values hidden: they come back if a field with the same key comes back.
 */
class ProfileService
{
    public const BIOGRAPHY_MAX = 2000;
    public const EXPERTISE_MAX = 20;
    public const TAG_MAX = 60;
    public const FIELDS_PER_ROLE = 20;
    public const OPTIONS_MAX = 30;
    public const LIST_ITEMS_MAX = 30;
    public const LIST_ITEM_MAX = 120;
    public const TEXT_MAX = 500;
    public const LONG_TEXT_MAX = 5000;
    public const EXPERTISE_KEY = 'expertise';

    // ── Field definitions ──────────────────────────────────────────────────────────────────────────────

    /** @return Collection<int, AccessRoleProfileField> a role's fields in this organization, in order */
    public function fields(int $organizationId, AccessRole $role): Collection
    {
        return AccessRoleProfileField::where('organization_id', $organizationId)->where('access_role_id', $role->id)
            ->orderBy('sort')->orderBy('id')->get();
    }

    public function createField(User $actor, int $organizationId, AccessRole $role, array $data): AccessRoleProfileField
    {
        Safeguards::assertCanHandleRole($actor, $role);
        if (AccessRoleProfileField::where('organization_id', $organizationId)->where('access_role_id', $role->id)->count() >= self::FIELDS_PER_ROLE) {
            throw new AccessRefused('A role can have up to '.self::FIELDS_PER_ROLE.' profile fields.', 'limit', 422);
        }
        $label = trim((string) $data['label']);
        $key = $this->cleanKey($data['key'] ?? null, $label);
        if (AccessRoleProfileField::where('organization_id', $organizationId)->where('access_role_id', $role->id)->where('key', $key)->exists()) {
            throw new AccessRefused('This role already has a field with this key.', 'key_taken', 422, ['errors' => ['key' => ['This role already has a field with this key.']]]);
        }
        $type = (string) $data['type'];
        $options = $this->cleanOptions($type, $data['options'] ?? null);

        return DB::transaction(function () use ($actor, $organizationId, $role, $label, $key, $type, $options, $data) {
            $field = AccessRoleProfileField::create([
                'organization_id' => $organizationId,
                'access_role_id' => $role->id,
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'options' => $options,
                'required' => (bool) ($data['required'] ?? false),
                'sort' => isset($data['sort']) ? (int) $data['sort'] : (int) AccessRoleProfileField::where('organization_id', $organizationId)->where('access_role_id', $role->id)->max('sort') + 1,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            AccessAudit::log($organizationId, $actor, 'profile_field_created', 'access_role', (int) $role->id, $role->name, [
                'field' => ['old' => null, 'new' => $this->describeField($field)],
            ]);

            return $field;
        });
    }

    public function updateField(User $actor, int $organizationId, AccessRole $role, AccessRoleProfileField $field, array $data): AccessRoleProfileField
    {
        Safeguards::assertCanHandleRole($actor, $role);
        $type = (string) ($data['type'] ?? $field->type);
        $options = array_key_exists('options', $data) || $type !== $field->type
            ? $this->cleanOptions($type, $data['options'] ?? ($type === 'select' ? $field->options : null))
            : $field->options;
        $old = $this->describeField($field);

        return DB::transaction(function () use ($actor, $organizationId, $role, $field, $data, $type, $options, $old) {
            $field->fill(array_filter([
                'label' => isset($data['label']) ? trim((string) $data['label']) : null,
                'required' => array_key_exists('required', $data) ? (bool) $data['required'] : null,
                'sort' => array_key_exists('sort', $data) && $data['sort'] !== null ? (int) $data['sort'] : null,
            ], fn ($v) => $v !== null));
            $field->type = $type;
            $field->options = $options;
            $field->updated_by = $actor->id;
            $field->save();
            $new = $this->describeField($field);
            if ($old !== $new) {
                AccessAudit::log($organizationId, $actor, 'profile_field_updated', 'access_role', (int) $role->id, $role->name, [
                    'field' => ['old' => $old, 'new' => $new],
                ]);
            }

            return $field;
        });
    }

    /** The definition goes; people's values stay hidden (they come back if a field with the same key comes back) */
    public function deleteField(User $actor, int $organizationId, AccessRole $role, AccessRoleProfileField $field): void
    {
        Safeguards::assertCanHandleRole($actor, $role);
        DB::transaction(function () use ($actor, $organizationId, $role, $field) {
            $old = $this->describeField($field);
            $field->delete();
            AccessAudit::log($organizationId, $actor, 'profile_field_deleted', 'access_role', (int) $role->id, $role->name, [
                'field' => ['old' => $old, 'new' => null],
            ]);
        });
    }

    /** @param list<int> $ids every field of the role, in the new order */
    public function reorder(User $actor, int $organizationId, AccessRole $role, array $ids): Collection
    {
        Safeguards::assertCanHandleRole($actor, $role);
        $fields = $this->fields($organizationId, $role);
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $have = $fields->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($have);
        $given = $ids;
        sort($given);
        if ($have !== $given) {
            throw new AccessRefused('List every field of this role once.', 'invalid', 422, ['errors' => ['ids' => ['List every field of this role once.']]]);
        }
        $old = $fields->pluck('label')->implode(', ');
        DB::transaction(function () use ($actor, $organizationId, $role, $ids, $old) {
            foreach ($ids as $i => $id) {
                AccessRoleProfileField::whereKey($id)->update(['sort' => $i + 1, 'updated_by' => $actor->id]);
            }
            $new = $this->fields($organizationId, $role)->pluck('label')->implode(', ');
            if ($old !== $new) {
                AccessAudit::log($organizationId, $actor, 'profile_field_updated', 'access_role', (int) $role->id, $role->name, [
                    'order' => ['old' => $old, 'new' => $new],
                ]);
            }
        });

        return $this->fields($organizationId, $role);
    }

    public function fieldPayload(AccessRoleProfileField $field): array
    {
        return [
            'id' => (int) $field->id,
            'role_id' => (int) $field->access_role_id,
            'key' => $field->key,
            'label' => $field->label,
            'type' => $field->type,
            'options' => $field->type === 'select' ? array_values((array) $field->options) : [],
            'required' => (bool) $field->required,
            'sort' => (int) $field->sort,
        ];
    }

    // ── Whose roles ────────────────────────────────────────────────────────────────────────────────────

    /**
     * The roles whose fields are on a member's profile: their base role (the owner counts as a Super Admin) and the
     * active extra roles they hold. Someone whose membership ended has none.
     *
     * @return Collection<int, AccessRole>
     */
    public function rolesOf(int $organizationId, User $member): Collection
    {
        return $this->rolesFor($organizationId, [(int) $member->id])[(int) $member->id] ?? collect();
    }

    /** @return array<int, Collection<int, AccessRole>> user id => roles (base first) */
    private function rolesFor(int $organizationId, array $userIds): array
    {
        $out = [];
        if (! $userIds) {
            return $out;
        }
        $system = AccessRole::whereNull('organization_id')->get()->keyBy('key');
        $ownerId = (int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
        $memberships = DB::table('organization_user_roles as m')->leftJoin('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.organization_id', $organizationId)->whereIn('m.user_id', $userIds)
            ->orderBy('m.id')->get(['m.user_id', 'm.status', 'r.name'])->keyBy('user_id');
        $assignments = AccessRoleAssignment::where('organization_id', $organizationId)->whereIn('user_id', $userIds)
            ->with('role')->orderBy('id')->get()->groupBy('user_id');

        foreach ($userIds as $userId) {
            $roles = collect();
            $membership = $memberships[$userId] ?? null;
            $ended = $membership && in_array($membership->status, ['revoked', 'declined'], true);
            if ($userId === $ownerId) {
                $base = SystemRoles::SUPER_ADMIN;
            } elseif ($membership && ! $ended) {
                $base = SystemRoles::forMembershipRole($membership->name);
            } else {
                $base = null;
            }
            if ($base && isset($system[$base])) {
                $roles->push($system[$base]);
            }
            if ($base) {
                foreach ($assignments[$userId] ?? [] as $assignment) {
                    $role = $assignment->role;
                    if ($role && ! $role->trashed() && $role->isActive() && ($role->organization_id === null || (int) $role->organization_id === $organizationId)) {
                        $roles->push($role);
                    }
                }
            }
            $out[$userId] = $roles->unique('id')->values();
        }

        return $out;
    }

    // ── A member's profile ─────────────────────────────────────────────────────────────────────────────

    /**
     * biography, expertise, the fields of each role the member holds with their values, and what is still to complete
     * (required fields without a value).
     */
    public function payload(int $organizationId, User $member): array
    {
        $roles = $this->rolesOf($organizationId, $member);
        $profile = MemberProfile::where('organization_id', $organizationId)->where('user_id', $member->id)->first();
        $values = MemberProfileValue::where('organization_id', $organizationId)->where('user_id', $member->id)
            ->orderBy('sort')->orderBy('id')->get();
        $fields = $roles->isEmpty() ? collect() : AccessRoleProfileField::where('organization_id', $organizationId)
            ->whereIn('access_role_id', $roles->pluck('id'))->orderBy('sort')->orderBy('id')->get()->groupBy('access_role_id');

        $roleFields = [];
        $toComplete = [];
        foreach ($roles as $role) {
            $items = [];
            foreach ($fields[$role->id] ?? [] as $field) {
                $value = $this->valueOf($values, (int) $role->id, $field);
                $missing = $field->required && $this->isEmpty($value);
                $items[] = $this->fieldPayload($field) + ['value' => $value, 'missing' => $missing];
                if ($missing) {
                    $toComplete[] = ['role_id' => (int) $role->id, 'role_name' => $role->name, 'key' => $field->key, 'label' => $field->label];
                }
            }
            if ($items) {
                $roleFields[] = ['role' => ['id' => (int) $role->id, 'key' => $role->key, 'name' => $role->name, 'is_system' => (bool) $role->is_system], 'fields' => $items];
            }
        }

        return [
            'biography' => $profile?->biography,
            'expertise' => $values->whereNull('access_role_id')->where('field_key', self::EXPERTISE_KEY)->pluck('value')->values()->all(),
            'role_fields' => $roleFields,
            'to_complete' => $toComplete,
            'profile_complete' => $toComplete === [],
        ];
    }

    /**
     * Short lines for the Team list: user id => { biography (first 140 characters), expertise (first 5 tags), to_complete
     * (how many required fields are empty) }.
     *
     * @return array<int, array{biography: ?string, expertise: list<string>, to_complete: int}>
     */
    public function summaries(int $organizationId, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (! $userIds) {
            return [];
        }
        $bios = MemberProfile::where('organization_id', $organizationId)->whereIn('user_id', $userIds)->pluck('biography', 'user_id');
        $values = MemberProfileValue::where('organization_id', $organizationId)->whereIn('user_id', $userIds)
            ->orderBy('sort')->orderBy('id')->get()->groupBy('user_id');
        $rolesBy = $this->rolesFor($organizationId, $userIds);
        $roleIds = collect($rolesBy)->flatten(1)->pluck('id')->unique()->values()->all();
        $required = $roleIds ? AccessRoleProfileField::where('organization_id', $organizationId)->whereIn('access_role_id', $roleIds)
            ->where('required', true)->get()->groupBy('access_role_id') : collect();

        $out = [];
        foreach ($userIds as $userId) {
            $mine = $values[$userId] ?? collect();
            $missing = 0;
            foreach ($rolesBy[$userId] ?? [] as $role) {
                foreach ($required[$role->id] ?? [] as $field) {
                    if ($this->isEmpty($this->valueOf($mine, (int) $role->id, $field))) {
                        $missing++;
                    }
                }
            }
            $bio = isset($bios[$userId]) ? trim((string) $bios[$userId]) : '';
            $out[$userId] = [
                'biography' => $bio !== '' ? Str::limit($bio, 140) : null,
                'expertise' => $mine->whereNull('access_role_id')->where('field_key', self::EXPERTISE_KEY)->pluck('value')->take(5)->values()->all(),
                'to_complete' => $missing,
            ];
        }

        return $out;
    }

    /**
     * Rules for biography, expertise and field values (validated again per field type in apply()).
     *
     * @return array<string, array>
     */
    public static function rules(): array
    {
        return [
            'biography' => ['sometimes', 'nullable', 'string', 'max:'.self::BIOGRAPHY_MAX],
            'expertise' => ['sometimes', 'nullable', 'array', 'max:'.self::EXPERTISE_MAX],
            'expertise.*' => ['nullable', 'string', 'max:'.self::TAG_MAX],
            'fields' => ['sometimes', 'nullable', 'array', 'max:200'],
            'fields.*.role_id' => ['required', 'integer'],
            'fields.*.key' => ['required', 'string', 'max:60'],
            'fields.*.value' => ['nullable'],
        ];
    }

    /**
     * Save the biography, expertise and field values given (keys not sent stay as they are). Returns the audit changes
     * (old and new, by name); nothing is logged here so a caller can add them to its own entry.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function apply(int $organizationId, User $actor, User $member, array $data): array
    {
        $roles = $this->rolesOf($organizationId, $member)->keyBy('id');
        $plan = [];
        foreach ((array) ($data['fields'] ?? []) as $i => $item) {
            $roleId = (int) ($item['role_id'] ?? 0);
            $key = (string) ($item['key'] ?? '');
            $field = isset($roles[$roleId]) ? AccessRoleProfileField::where('organization_id', $organizationId)
                ->where('access_role_id', $roleId)->where('key', $key)->first() : null;
            if (! $field) {
                throw new AccessRefused('This field is not on this profile.', 'invalid', 422, ['errors' => ["fields.{$i}.key" => ['This field is not on this profile.']]]);
            }
            $plan[] = [$field, $roles[$roleId], $this->cleanValue($field, $item['value'] ?? null, "fields.{$i}.value")];
        }
        $expertise = array_key_exists('expertise', $data) ? $this->cleanTags((array) ($data['expertise'] ?? [])) : null;

        return DB::transaction(function () use ($organizationId, $actor, $member, $data, $plan, $expertise) {
            $changes = [];
            if (array_key_exists('biography', $data)) {
                $profile = MemberProfile::firstOrNew(['organization_id' => $organizationId, 'user_id' => $member->id]);
                $old = $profile->biography;
                $new = trim((string) ($data['biography'] ?? '')) ?: null;
                if ($old !== $new) {
                    $profile->biography = $new;
                    $profile->updated_by = $actor->id;
                    $profile->save();
                    $changes['biography'] = ['old' => $old !== null ? Str::limit($old, 200) : null, 'new' => $new !== null ? Str::limit($new, 200) : null];
                }
            }
            if ($expertise !== null) {
                $old = $this->rows($organizationId, (int) $member->id, null, self::EXPERTISE_KEY);
                if ($old !== $expertise) {
                    $this->writeRows($organizationId, (int) $member->id, null, self::EXPERTISE_KEY, $expertise);
                    $changes['expertise'] = ['old' => $old ? implode(', ', $old) : null, 'new' => $expertise ? implode(', ', $expertise) : null];
                }
            }
            foreach ($plan as [$field, $role, $value]) {
                $old = $this->rows($organizationId, (int) $member->id, (int) $role->id, $field->key);
                $rows = $value === null ? [] : (is_array($value) ? $value : [$value]);
                if ($old !== $rows) {
                    $this->writeRows($organizationId, (int) $member->id, (int) $role->id, $field->key, $rows);
                    $changes[Str::limit($role->name.': '.$field->label, 120, '')] = [
                        'old' => $old ? Str::limit(implode(', ', $old), 200) : null,
                        'new' => $rows ? Str::limit(implode(', ', $rows), 200) : null,
                    ];
                }
            }

            return $changes;
        });
    }

    /** A team member's own edit, or someone else's: audited, and the member is told when someone else changed it */
    public function record(int $organizationId, User $actor, User $member, array $changes): void
    {
        if (! $changes) {
            return;
        }
        AccessAudit::log($organizationId, $actor, 'profile_updated', 'member', (int) $member->id, $this->name($member), $changes);
        $this->notifyMember($actor, $member);
    }

    public function notifyMember(User $actor, User $member): void
    {
        if ((int) $actor->id === (int) $member->id) {
            return;
        }
        try {
            (new NotificationService())->create((int) $member->id, (int) $actor->id,
                $this->name($actor).' updated your team profile. Open Settings › Profile to see it.', 'dashboard.programOrg.settings', 'organization');
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['member_profile_notice' => $member->id]);
        }
    }

    /** Only active members (and the owner) have a profile to edit; another organization's person is "not found" */
    public function assertActiveMember(int $organizationId, User $member): void
    {
        if ((int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id') === (int) $member->id) {
            return;
        }
        $membership = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $member->id)->first();
        if (! $membership || in_array($membership->status, ['revoked', 'declined'], true)) {
            throw new AccessRefused('Team member not found in your organization.', 'not_found', 404);
        }
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    private function valueOf(Collection $values, int $roleId, AccessRoleProfileField $field)
    {
        $rows = $values->where('access_role_id', $roleId)->where('field_key', $field->key)->sortBy('sort')->pluck('value')->values()->all();
        if ($field->type === 'list') {
            return $rows;
        }

        return $rows[0] ?? null;
    }

    private function isEmpty($value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /** @return list<string> */
    private function rows(int $organizationId, int $userId, ?int $roleId, string $key): array
    {
        return MemberProfileValue::where('organization_id', $organizationId)->where('user_id', $userId)
            ->where('access_role_id', $roleId)->where('field_key', $key)->orderBy('sort')->orderBy('id')->pluck('value')->all();
    }

    private function writeRows(int $organizationId, int $userId, ?int $roleId, string $key, array $values): void
    {
        MemberProfileValue::where('organization_id', $organizationId)->where('user_id', $userId)
            ->where('access_role_id', $roleId)->where('field_key', $key)->delete();
        foreach (array_values($values) as $i => $value) {
            MemberProfileValue::create([
                'organization_id' => $organizationId, 'user_id' => $userId, 'access_role_id' => $roleId,
                'field_key' => $key, 'value' => $value, 'sort' => $i,
            ]);
        }
    }

    /** @return string|list<string>|null */
    private function cleanValue(AccessRoleProfileField $field, $value, string $at)
    {
        $refuse = fn (string $message) => new AccessRefused($message, 'invalid', 422, ['errors' => [$at => [$message]]]);
        if ($field->type === 'list') {
            if ($value === null || $value === '') {
                return null;
            }
            if (! is_array($value)) {
                throw $refuse($field->label.' must be a list.');
            }
            $items = [];
            foreach ($value as $item) {
                if ($item === null) {
                    continue; // an empty item (the request turns "" into null)
                }
                if (! is_scalar($item)) {
                    throw $refuse($field->label.' must be a list of short texts.');
                }
                $item = trim((string) $item);
                if ($item === '') {
                    continue;
                }
                if (strlen($item) > self::LIST_ITEM_MAX) {
                    throw $refuse('Each item of '.$field->label.' can have up to '.self::LIST_ITEM_MAX.' characters.');
                }
                if (! in_array(Str::lower($item), array_map([Str::class, 'lower'], $items), true)) {
                    $items[] = $item;
                }
            }
            if (count($items) > self::LIST_ITEMS_MAX) {
                throw $refuse($field->label.' can have up to '.self::LIST_ITEMS_MAX.' items.');
            }

            return $items ?: null;
        }
        if ($value === null) {
            return null;
        }
        if (! is_scalar($value)) {
            throw $refuse($field->label.' must be text.');
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if ($field->type === 'select') {
            if (! in_array($value, (array) $field->options, true)) {
                throw $refuse('Choose one of the options for '.$field->label.'.');
            }

            return $value;
        }
        $max = $field->type === 'long_text' ? self::LONG_TEXT_MAX : self::TEXT_MAX;
        if (strlen($value) > $max) {
            throw $refuse($field->label.' can have up to '.$max.' characters.');
        }

        return $value;
    }

    /** @return list<string> trimmed, without empty or repeated tags (case ignored) */
    private function cleanTags(array $tags): array
    {
        $out = [];
        foreach ($tags as $tag) {
            $tag = trim((string) $tag);
            if ($tag !== '' && ! in_array(Str::lower($tag), array_map([Str::class, 'lower'], $out), true)) {
                $out[] = $tag;
            }
        }

        return array_slice($out, 0, self::EXPERTISE_MAX);
    }

    private function cleanKey(?string $key, string $label): string
    {
        $key = trim((string) $key);
        if ($key === '') {
            $key = Str::limit(Str::slug($label, '_'), 60, '') ?: 'field';
        }
        if (! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key)) {
            throw new AccessRefused('Use lowercase letters, numbers and _ for the key, starting with a letter.', 'invalid', 422, ['errors' => ['key' => ['Use lowercase letters, numbers and _, starting with a letter.']]]);
        }

        return $key;
    }

    /** @return list<string>|null a select field's options (1 to 30, trimmed, no repeats); null for other types */
    private function cleanOptions(string $type, $options): ?array
    {
        if ($type !== 'select') {
            return null;
        }
        $clean = [];
        foreach ((array) $options as $option) {
            $option = trim((string) $option);
            if ($option !== '' && ! in_array($option, $clean, true)) {
                $clean[] = Str::limit($option, self::LIST_ITEM_MAX, '');
            }
        }
        if (! $clean || count($clean) > self::OPTIONS_MAX) {
            throw new AccessRefused('A choice field needs 1 to '.self::OPTIONS_MAX.' options.', 'invalid', 422, ['errors' => ['options' => ['Add 1 to '.self::OPTIONS_MAX.' options.']]]);
        }

        return $clean;
    }

    private function describeField(AccessRoleProfileField $field): string
    {
        $options = $field->type === 'select' && $field->options ? ' ['.implode(' | ', (array) $field->options).']' : '';

        return Str::limit($field->label.' ('.$field->key.', '.$field->type.($field->required ? ', required' : '').')'.$options, 500, '');
    }

    private function name(User $user): string
    {
        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
