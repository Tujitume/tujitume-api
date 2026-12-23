<?php

namespace App\Modules\Governance\Services;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Modules;
use App\Modules\Governance\Models\GovernanceSetting;
use App\Modules\Governance\Models\PurgeRun;
use App\Modules\Governance\Support\AuditContext;
use Illuminate\Support\Facades\DB;

/**
 * Audit retention (Q-06): entries are kept 7 years by default, 1 to 10 per organization, and are never editable. The
 * daily purge deletes entries older than the setting, for organizations with the governance module on, at most once a
 * day each (running it again the same day does nothing), and records its own run.
 */
class RetentionService
{
    public const DEFAULT_YEARS = 7;
    public const MIN_YEARS = 1;
    public const MAX_YEARS = 10;

    public function years(int $organizationId): int
    {
        $years = GovernanceSetting::where('organization_id', $organizationId)->value('audit_retention_years');

        return $years ? (int) $years : self::DEFAULT_YEARS;
    }

    public function settings(int $organizationId): array
    {
        $row = GovernanceSetting::where('organization_id', $organizationId)->first();
        $years = $row ? (int) $row->audit_retention_years : self::DEFAULT_YEARS;
        $last = PurgeRun::where('organization_id', $organizationId)->orderByDesc('id')->first();

        return [
            'audit_retention_years' => $years,
            'default_years' => self::DEFAULT_YEARS,
            'min_years' => self::MIN_YEARS,
            'max_years' => self::MAX_YEARS,
            'is_default' => $row === null,
            'kept_since' => now()->subYears($years)->toISOString(),
            'entries_editable' => false,
            'updated_at' => $row?->updated_at?->toISOString(),
            'last_purge' => $last ? $this->presentRun($last) : null,
        ];
    }

    public function update(User $actor, int $organizationId, int $years, bool $confirmed): array
    {
        if ($years < self::MIN_YEARS || $years > self::MAX_YEARS) {
            throw new AccessRefused('Choose between '.self::MIN_YEARS.' and '.self::MAX_YEARS.' years.', 'invalid', 422, ['errors' => ['audit_retention_years' => ['Choose between '.self::MIN_YEARS.' and '.self::MAX_YEARS.' years.']]]);
        }
        $old = $this->years($organizationId);
        if ($years < $old && ! $confirmed) {
            throw new AccessRefused('A shorter retention deletes older audit entries at the next purge. Confirm to continue.', 'confirm_required', 422, ['errors' => ['confirm' => ['Confirm the shorter retention.']]]);
        }
        if ($years !== $old) {
            DB::transaction(function () use ($actor, $organizationId, $years, $old) {
                GovernanceSetting::updateOrCreate(['organization_id' => $organizationId], ['audit_retention_years' => $years, 'updated_by' => $actor->id]);
                AccessAudit::log($organizationId, $actor, 'retention_changed', 'governance_setting', $organizationId, 'Audit retention', [
                    'audit_retention_years' => ['old' => $old, 'new' => $years],
                ]);
            });
        }

        return $this->settings($organizationId);
    }

    /** @return list<int> organizations the purge looks at: the governance module on */
    public function organizations(): array
    {
        if (! Modules::platformOn('governance')) {
            return [];
        }
        $ids = config('program_modules.all_organizations')
            ? Organization::query()->orderBy('id')->pluck('id')
            : DB::table('organization_features')->where('feature', 'governance')->orderBy('organization_id')->pluck('organization_id');

        return $ids->map(fn ($id) => (int) $id)->filter(fn ($id) => Modules::on('governance', $id))->values()->all();
    }

    /** @return array{organizations:int, deleted:int, skipped:int} */
    public function purgeAll(): array
    {
        $done = ['organizations' => 0, 'deleted' => 0, 'skipped' => 0];
        foreach ($this->organizations() as $organizationId) {
            $run = $this->purge($organizationId);
            if ($run === null) {
                $done['skipped']++;
                continue;
            }
            $done['organizations']++;
            $done['deleted'] += (int) $run->deleted;
        }

        return $done;
    }

    /** One organization's purge; null when it already ran today */
    public function purge(int $organizationId): ?PurgeRun
    {
        $years = $this->years($organizationId);
        $cutoff = now()->subYears($years);
        try {
            $run = PurgeRun::create([
                'organization_id' => $organizationId, 'run_on' => now()->toDateString(), 'retention_years' => $years, 'cutoff' => $cutoff,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            return null; // already ran today (unique organization + day)
        }

        $deleted = AuditContext::purging(function () use ($organizationId, $cutoff) {
            $total = 0;
            do {
                $ids = DB::table('organization_audit_logs')->where('organization_id', $organizationId)->where('created_at', '<', $cutoff)
                    ->orderBy('id')->limit(1000)->pluck('id');
                if ($ids->isNotEmpty()) {
                    $total += DB::table('organization_audit_logs')->whereIn('id', $ids)->delete();
                }
            } while ($ids->count() === 1000);

            return $total;
        });

        $run->update(['deleted' => $deleted, 'finished_at' => now()]);
        if ($deleted > 0) {
            AccessAudit::log($organizationId, null, 'audit_purged', 'audit_log', null, 'Audit retention purge', [
                'deleted' => ['old' => null, 'new' => $deleted],
                'older_than' => ['old' => null, 'new' => $cutoff->toDateTimeString()],
                'retention_years' => ['old' => null, 'new' => $years],
            ]);
        }

        return $run;
    }

    public function presentRun(PurgeRun $run): array
    {
        return [
            'id' => (int) $run->id,
            'run_on' => $run->run_on?->toDateString(),
            'retention_years' => (int) $run->retention_years,
            'cutoff' => $run->cutoff?->toISOString(),
            'deleted' => (int) $run->deleted,
            'finished_at' => $run->finished_at?->toISOString(),
        ];
    }
}
