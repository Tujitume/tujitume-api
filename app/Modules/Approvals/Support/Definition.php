<?php

namespace App\Modules\Approvals\Support;

use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Services\Approvers;

/**
 * Checks and tidies a template definition before it is saved as a version:
 *
 *   flow                    sequential (default) | parallel
 *   prevent_self_approval   true (default): the submitter never decides their own request
 *   bypass_role_ids         roles whose holders' requests are approved at once
 *   steps[]                 1 to 10:
 *     name, approver_role_ids[], approver_user_ids[]   at least one role or person
 *     rule one|quorum|all, quorum (2..20, quorum only)
 *     checkpoint, requires_signature, comment_required, can_edit, editable_fields[]
 *     parallel_with_previous  (sequential flow) runs at the same time as the step before
 *     conditions[] {field, operator, value}, condition_match all|any
 *     due_hours, reminder_hours, escalate_after_hours (1..2160), escalate_to_user_id | escalate_to_role_id
 */
final class Definition
{
    public const MAX_STEPS = 10;
    public const MAX_HOURS = 2160; // 90 days
    public const RULES = ['one', 'quorum', 'all'];
    public const FLOWS = ['sequential', 'parallel'];

    /** @return array the normalized definition */
    public static function normalize(int $organizationId, string $permission, array $input): array
    {
        $errors = [];
        $flow = (string) ($input['flow'] ?? 'sequential');
        if (! in_array($flow, self::FLOWS, true)) {
            $errors['definition.flow'][] = 'Choose sequential or parallel.';
        }

        $roleIds = AccessRole::availableTo($organizationId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $bypass = self::ids($input['bypass_role_ids'] ?? []);
        foreach ($bypass as $id) {
            if (! in_array($id, $roleIds, true)) {
                $errors['definition.bypass_role_ids'][] = "Role {$id} is not one of your organization's roles.";
            }
        }

        $steps = array_values((array) ($input['steps'] ?? []));
        if ($steps === []) {
            $errors['definition.steps'][] = 'Add at least one step.';
        }
        if (count($steps) > self::MAX_STEPS) {
            $errors['definition.steps'][] = 'A template has at most '.self::MAX_STEPS.' steps.';
        }

        $handlerFields = ApprovalGate::editableFieldsFor($permission);
        $out = [];
        foreach (array_slice($steps, 0, self::MAX_STEPS) as $i => $step) {
            $key = "definition.steps.{$i}";
            $step = is_array($step) ? $step : [];
            $name = trim((string) ($step['name'] ?? ''));
            if ($name === '' || strlen($name) > 150) {
                $errors["{$key}.name"][] = 'Give the step a name (up to 150 characters).';
            }
            $roles = self::ids($step['approver_role_ids'] ?? []);
            $people = self::ids($step['approver_user_ids'] ?? []);
            foreach ($roles as $id) {
                if (! in_array($id, $roleIds, true)) {
                    $errors["{$key}.approver_role_ids"][] = "Role {$id} is not one of your organization's roles.";
                }
            }
            foreach ($people as $id) {
                if (! Approvers::isMember($organizationId, $id)) {
                    $errors["{$key}.approver_user_ids"][] = "Person {$id} is not an active member of your team.";
                }
            }
            if ($roles === [] && $people === []) {
                $errors["{$key}.approver_role_ids"][] = 'Choose at least one role or person who approves this step.';
            }

            $rule = (string) ($step['rule'] ?? 'one');
            $quorum = null;
            if (! in_array($rule, self::RULES, true)) {
                $errors["{$key}.rule"][] = 'Choose one approver, a quorum or everyone.';
            } elseif ($rule === 'quorum') {
                $quorum = filter_var($step['quorum'] ?? null, FILTER_VALIDATE_INT);
                if ($quorum === false || $quorum < 2 || $quorum > 20) {
                    $errors["{$key}.quorum"][] = 'A quorum is between 2 and 20 approvals.';
                    $quorum = null;
                } elseif ($roles === [] && count($people) < $quorum) {
                    $errors["{$key}.quorum"][] = 'The quorum is larger than the number of people chosen.';
                }
            }

            $checkpoint = (bool) ($step['checkpoint'] ?? false);
            $canEdit = (bool) ($step['can_edit'] ?? false);
            $fields = array_values(array_unique(array_filter(array_map(fn ($f) => trim((string) $f), (array) ($step['editable_fields'] ?? [])))));
            if (! $canEdit) {
                $fields = [];
            }
            foreach ($fields as $field) {
                if (! preg_match(Conditions::FIELD_PATTERN, $field)) {
                    $errors["{$key}.editable_fields"][] = "'{$field}' is not a field name.";
                } elseif ($handlerFields !== null && ! in_array($field, $handlerFields, true)) {
                    $errors["{$key}.editable_fields"][] = "'{$field}' cannot be edited by approvers of this action.";
                }
            }
            if ($canEdit && $fields === []) {
                $errors["{$key}.editable_fields"][] = 'Choose the fields approvers may edit, or turn editing off.';
            }

            $conditions = [];
            foreach (array_values((array) ($step['conditions'] ?? [])) as $c => $condition) {
                $condition = is_array($condition) ? $condition : [];
                $field = trim((string) ($condition['field'] ?? ''));
                $operator = (string) ($condition['operator'] ?? '');
                $value = $condition['value'] ?? null;
                if (! preg_match(Conditions::FIELD_PATTERN, $field)) {
                    $errors["{$key}.conditions.{$c}.field"][] = 'Use a field of the request, for example amount.';
                }
                if (! in_array($operator, Conditions::OPERATORS, true)) {
                    $errors["{$key}.conditions.{$c}.operator"][] = 'Unknown operator.';
                }
                if (in_array($operator, ['in', 'not_in'], true)) {
                    $value = array_values(array_filter((array) $value, fn ($v) => is_scalar($v)));
                    if ($value === [] || count($value) > 50) {
                        $errors["{$key}.conditions.{$c}.value"][] = 'Give 1 to 50 values.';
                    }
                } elseif (! is_scalar($value) || strlen((string) $value) > 100) {
                    $errors["{$key}.conditions.{$c}.value"][] = 'Give a value (up to 100 characters).';
                } elseif (in_array($operator, ['gt', 'gte', 'lt', 'lte'], true) && ! is_numeric($value)) {
                    $errors["{$key}.conditions.{$c}.value"][] = 'Compare with a number.';
                }
                $conditions[] = ['field' => $field, 'operator' => $operator, 'value' => is_string($value) && is_numeric($value) ? $value + 0 : $value];
            }
            if (count($conditions) > 10) {
                $errors["{$key}.conditions"][] = 'A step has at most 10 conditions.';
            }
            $match = (string) ($step['condition_match'] ?? 'all');
            if (! in_array($match, ['all', 'any'], true)) {
                $errors["{$key}.condition_match"][] = 'Choose all or any.';
            }

            $hours = [];
            foreach (['due_hours', 'reminder_hours', 'escalate_after_hours'] as $h) {
                $value = $step[$h] ?? null;
                if ($value === null || $value === '') {
                    $hours[$h] = null;
                    continue;
                }
                $int = filter_var($value, FILTER_VALIDATE_INT);
                if ($int === false || $int < 1 || $int > self::MAX_HOURS) {
                    $errors["{$key}.{$h}"][] = 'Give a number of hours between 1 and '.self::MAX_HOURS.'.';
                    $hours[$h] = null;
                } else {
                    $hours[$h] = $int;
                }
            }
            $escalateUser = self::ids([$step['escalate_to_user_id'] ?? null])[0] ?? null;
            $escalateRole = self::ids([$step['escalate_to_role_id'] ?? null])[0] ?? null;
            if ($hours['escalate_after_hours'] !== null && $escalateUser === null && $escalateRole === null) {
                $errors["{$key}.escalate_to_user_id"][] = 'Choose the person or role to escalate to.';
            }
            if ($escalateUser !== null && $escalateRole !== null) {
                $errors["{$key}.escalate_to_user_id"][] = 'Escalate to a person or a role, not both.';
            }
            if ($escalateUser !== null && ! Approvers::isMember($organizationId, $escalateUser)) {
                $errors["{$key}.escalate_to_user_id"][] = 'This person is not an active member of your team.';
            }
            if ($escalateRole !== null && ! in_array($escalateRole, $roleIds, true)) {
                $errors["{$key}.escalate_to_role_id"][] = "Role {$escalateRole} is not one of your organization's roles.";
            }
            if (($escalateUser !== null || $escalateRole !== null) && $hours['escalate_after_hours'] === null) {
                $errors["{$key}.escalate_after_hours"][] = 'Say after how many hours to escalate.';
            }

            $out[] = [
                'name' => $name,
                'approver_role_ids' => $roles,
                'approver_user_ids' => $people,
                'rule' => $rule,
                'quorum' => $rule === 'quorum' ? $quorum : null,
                'checkpoint' => $checkpoint,
                'requires_signature' => (bool) ($step['requires_signature'] ?? false),
                'comment_required' => (bool) ($step['comment_required'] ?? false),
                'can_edit' => $canEdit,
                'editable_fields' => $fields,
                'parallel_with_previous' => $flow === 'sequential' && $i > 0 && (bool) ($step['parallel_with_previous'] ?? false),
                'conditions' => $conditions,
                'condition_match' => $match,
                'due_hours' => $hours['due_hours'],
                'reminder_hours' => $hours['reminder_hours'],
                'escalate_after_hours' => $hours['escalate_after_hours'],
                'escalate_to_user_id' => $escalateUser,
                'escalate_to_role_id' => $escalateRole,
            ];
        }

        if ($errors) {
            $first = reset($errors)[0];
            throw new AccessRefused($first, 'invalid', 422, ['errors' => $errors]);
        }

        return [
            'flow' => $flow,
            'prevent_self_approval' => array_key_exists('prevent_self_approval', $input) ? (bool) $input['prevent_self_approval'] : true,
            'bypass_role_ids' => $bypass,
            'steps' => $out,
        ];
    }

    /**
     * The steps that apply to this context, with their stage (steps of one stage run at the same time).
     *
     * @return array<int, int> step index => stage (only the steps that apply)
     */
    public static function stages(array $definition, array $context): array
    {
        $stages = [];
        $stage = 0;
        foreach (array_values($definition['steps'] ?? []) as $i => $step) {
            if (! Conditions::hold((array) ($step['conditions'] ?? []), (string) ($step['condition_match'] ?? 'all'), $context)) {
                continue;
            }
            if (($definition['flow'] ?? 'sequential') === 'parallel') {
                $stage = 1;
            } elseif ($stage === 0 || ! ($step['parallel_with_previous'] ?? false)) {
                $stage++;
            }
            $stages[$i] = $stage;
        }

        return $stages;
    }

    /** @return list<int> distinct positive ids */
    public static function ids($values): array
    {
        $ids = [];
        foreach ((array) $values as $value) {
            $int = filter_var($value, FILTER_VALIDATE_INT);
            if ($int !== false && $int > 0) {
                $ids[] = (int) $int;
            }
        }

        return array_values(array_unique($ids));
    }
}
