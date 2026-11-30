<?php

namespace App\Modules\Commercial\Console;

use App\Models\Admin;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Console\Command;

/** Assign or revoke a commercial staff permission (manage | approve | finance). Approve/finance are only assigned here. */
class CommercialStaff extends Command
{
    protected $signature = 'commercial:staff {email} {permission : manage|approve|finance} {--revoke}';

    protected $description = 'Assign (or revoke) a commercial console permission for a platform admin.';

    public function handle(): int
    {
        $admin = Admin::where('email', $this->argument('email'))->first();
        if (! $admin) {
            $this->error('No admin with that email.');

            return self::FAILURE;
        }
        $permission = (string) $this->argument('permission');
        if (! in_array($permission, StaffAccess::PERMISSIONS, true)) {
            $this->error('Permission must be manage, approve or finance.');

            return self::INVALID;
        }
        $this->option('revoke') ? StaffAccess::revoke($admin->id, $permission) : StaffAccess::assign($admin->id, $permission);
        $this->info(($this->option('revoke') ? 'Revoked ' : 'Assigned ').$permission.' for '.$admin->email.'. Now: '.implode(', ', StaffAccess::of($admin->id)));

        return self::SUCCESS;
    }
}
