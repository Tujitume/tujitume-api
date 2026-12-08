<?php

namespace Tests\Flow\Hooks;

use App\Models\Admin;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Support\Facades\Hash;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\Placeholders;
use Tests\Flow\Support\FixtureFiles;

/**
 * Setup the platform does outside the program module (there is no API for it): platform staff accounts and their
 * commercial permissions, and the generated document fixtures. Called from the spec with `do: php`.
 */
class Setup
{
    /** Platform staff (admins table, session guard "admin"): admin1 prepares (manage, finance), admin2 approves. */
    public function staff(Context $ctx, array $args, Placeholders $ph): array
    {
        $out = [];
        foreach ($ctx->dataset['accounts'] as $key => $def) {
            if (($def['guard'] ?? null) !== 'admin') {
                continue;
            }
            $admin = Admin::updateOrCreate(['email' => $def['email']], [
                'name' => $def['name'] ?? $key,
                'password' => Hash::make($def['password'] ?? $ctx->dataset['password']),
            ]);
            $permissions = ($def['role'] ?? '') === 'approver' ? ['approve', 'manage'] : ['manage', 'finance'];
            foreach ($permissions as $permission) {
                StaffAccess::assign($admin->id, $permission);
            }
            $out[$key] = ['id' => $admin->id, 'permissions' => $permissions];
        }

        return $out;
    }

    /** Generate tests/Fixtures/ProgramFlow/files when missing (pitch decks, business plans, MPRV files…). */
    public function files(Context $ctx, array $args, Placeholders $ph): array
    {
        $dir = base_path('tests/Fixtures/ProgramFlow/files');
        $missing = ! is_file("{$dir}/pitch_deck_APP-001.pdf") || ! is_file("{$dir}/business_plan_APP-010.pdf") || ! is_file("{$dir}/site-photo.jpg");

        return ['generated' => $missing ? count(FixtureFiles::generate($dir)) : 0, 'dir' => $dir];
    }
}
