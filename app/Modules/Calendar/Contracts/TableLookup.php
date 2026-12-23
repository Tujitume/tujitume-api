<?php

namespace App\Modules\Calendar\Contracts;

use App\Modules\Access\Modules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The shipped Library and Survey lookups: a read-only look at the other module's table (library_items, surveys) for a
 * record of the organization that is not deleted, while that module is on for the organization. Without the module
 * (table missing or switched off) every reference is refused (422 not_available).
 */
class TableLookup implements LibraryLookup, SurveyLookup
{
    public function __construct(private string $table, private string $module)
    {
    }

    public function available(?int $organizationId = null): bool
    {
        if (! Schema::hasTable($this->table)) {
            return false;
        }

        return $organizationId ? Modules::on($this->module, $organizationId) : Modules::platformOn($this->module);
    }

    public function titleOf(int $organizationId, int $id): ?string
    {
        if (! $this->available($organizationId)) {
            return null;
        }
        $row = DB::table($this->table)->where('organization_id', $organizationId)->where('id', $id)->whereNull('deleted_at')->first(['title']);

        return $row ? (string) $row->title : null;
    }
}
