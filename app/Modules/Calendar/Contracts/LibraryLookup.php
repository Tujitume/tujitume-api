<?php

namespace App\Modules\Calendar\Contracts;

/**
 * The Library module (Phase 6) answers whether a library item exists in an organization, for pre-reading and
 * post-session material references ({type: 'library_item', id}). The shipped binding (TableLookup) reads the Library's table read-only; the Library may bind its own.
 */
interface LibraryLookup
{
    /** The module is installed and on (for this organization, when given) */
    public function available(?int $organizationId = null): bool;

    /** The item's title when it exists in this organization, else null */
    public function titleOf(int $organizationId, int $itemId): ?string;
}
