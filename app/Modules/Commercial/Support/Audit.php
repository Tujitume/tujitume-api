<?php

namespace App\Modules\Commercial\Support;

use App\Modules\Commercial\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** Append-only audit trail for every pricing, policy, rate, concession, approval, contract, control and credit change. */
class Audit
{
    public static function record(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null, ?array $actor = null): void
    {
        [$type, $id] = $actor ?? self::actor();
        AuditLog::create([
            'actor_type' => $type, 'actor_id' => $id, 'action' => $action,
            'subject_type' => $subject ? self::subjectType($subject) : null, 'subject_id' => $subject?->getKey(),
            'before' => $before ? self::clean($before) : null, 'after' => $after ? self::clean($after) : null,
            'ip' => app()->runningInConsole() ? null : request()?->ip(), 'created_at' => now(),
        ]);
    }

    /** @return array{0:string,1:?int} */
    public static function actor(): array
    {
        if ($admin = Auth::guard('admin')->user()) return ['admin', (int) $admin->getKey()];
        if ($user = Auth::guard('sanctum')->user() ?? Auth::user()) return ['user', (int) $user->getKey()];

        return ['system', null];
    }

    public static function subjectType(Model $m): string
    {
        return str_replace('commercial_', '', $m->getTable());
    }

    private static function clean(array $data): array
    {
        unset($data['updated_at'], $data['created_at']);

        return $data;
    }
}
