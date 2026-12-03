<?php

namespace Tests\Feature\Commercial;

use Tests\Feature\Programs\ProgramTestCase;

/**
 * Commercial tests run on top of the program fixtures (an organization with owner, program, round, application).
 * Clock is frozen per test for deterministic dates. Money: USD. FX: 129 KES per USD (stored snapshot, no HTTP).
 */
abstract class CommercialTestCase extends ProgramTestCase
{
    use CommercialFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01 09:00:00'));
        $this->enableCommercial();
        $this->seed(\Database\Seeders\RoleSeeder::class);
    }
}
