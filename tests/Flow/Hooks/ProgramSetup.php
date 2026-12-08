<?php

namespace Tests\Flow\Hooks;

use App\Models\Auth\User;
use Illuminate\Support\Facades\DB;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\MissingValue;
use Tests\Flow\Runner\Placeholders;

/**
 * Program-setup work that only a platform admin does, outside the program API. Called from the spec with `do: php`.
 */
class ProgramSetup
{
    /**
     * A platform admin approves the organization's KYC (args: actor = the org owner's dataset key). Only the
     * organization wallet needs it (OrganizationWalletController::setup).
     */
    public function approveOrganizationKyc(Context $ctx, array $args, Placeholders $ph): array
    {
        $email = $ctx->dataset['accounts'][$args['actor'] ?? 'po']['email'] ?? null;
        $user = $email ? User::where('email', $email)->first() : null;
        if (! $user || ! $user->organization_id) {
            throw new MissingValue("no organization owner {$email} yet");
        }
        $now = now();
        $id = DB::table('kyc_verifications')->insertGetId([
            'user_id' => $user->id,
            'organization_id' => $user->organization_id,
            'verification_type' => 'organization',
            'status' => 'verified',
            'submitted_at' => $now->copy()->subDay(),
            'reviewed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['id' => $id, 'organization_id' => $user->organization_id, 'status' => 'verified'];
    }

    /**
     * Workaround W-09 (F-303, F-304, F-305): applications a NEG-10 step should have been refused but were accepted
     * are removed again, so the program keeps the ten applicants of A.5. There is no withdraw API. Keeps every
     * application captured as `app.APP-0NN.id`; removes the rest of the program's applications and every row that
     * points at them. Files the test-data generator wrote straight into public/ for them (F-1407) are deleted too.
     * Args: program_id.
     */
    public function removeExtraApplications(Context $ctx, array $args, Placeholders $ph): array
    {
        $programId = (int) ($args['program_id'] ?? 0);
        $keep = [];
        foreach (\Tests\Flow\Support\Refs::all() as $key => $value) {
            if (preg_match('/^app\.APP-\d+\.id$/', $key)) {
                $keep[] = (int) $value;
            }
        }
        $extra = DB::table('program_applications')->where('program_id', $programId)->whereNotIn('id', $keep)->pluck('id')->all();
        if ($extra === []) {
            return ['removed' => 0, 'kept' => count($keep)];
        }
        $tables = DB::getDriverName() === 'sqlite'
            ? array_column(DB::select("select name from sqlite_master where type = 'table'"), 'name')
            : array_map(fn ($row) => array_values((array) $row)[0], DB::select('SHOW TABLES'));
        $children = [];
        $files = self::publicFiles(DB::table('program_applications')->whereIn('id', $extra)->get()->all());
        foreach ($tables as $table) {
            if ($table === 'program_applications') {
                continue;
            }
            foreach (['application_id', 'program_application_id'] as $column) {
                if (\Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                    $query = DB::table($table)->whereIn($column, $extra);
                    $files = array_merge($files, self::publicFiles($query->get()->all()));
                    $n = $query->delete();
                    if ($n) {
                        $children[$table] = $n;
                    }
                }
            }
        }
        DB::table('program_applications')->whereIn('id', $extra)->delete();
        foreach (array_unique($files) as $path) {
            @unlink($path);
            @rmdir(dirname($path));          // rounds/{id}, if now empty
            @rmdir(dirname($path, 2));       // rounds, if now empty (never the program folder)
        }

        return ['removed' => count($extra), 'ids' => $extra, 'rows' => $children, 'files' => count(array_unique($files)), 'kept' => count($keep)];
    }

    /** Paths under public/files/programApps named in these rows (the generator stores them relative to public/). */
    private static function publicFiles(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            foreach ((array) $row as $value) {
                if (is_string($value) && str_starts_with($value, 'files/programApps/') && is_file(public_path($value))) {
                    $out[] = public_path($value);
                }
            }
        }

        return $out;
    }
}
