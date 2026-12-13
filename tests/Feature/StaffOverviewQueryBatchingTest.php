<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ProgrammeOutcome;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Staff Overview must not issue one query per apprentice (13 s on the live full-provider scope). */
class StaffOverviewQueryBatchingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function queriesFor(User $admin): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('dashboard.index'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function addApprentices(int $n): void
    {
        Apprentice::factory()->count($n)->create()->each(function (Apprentice $a): void {
            ProgrammeOutcome::create(['apprentice_id' => $a->id, 'context' => ['status' => 'Active', 'sourceRef' => 'Fictional source']]);
        });
    }

    public function test_dashboard_query_count_does_not_grow_with_apprentice_count(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->addApprentices(5);
        $small = $this->queriesFor($admin);
        $this->addApprentices(25);
        $large = $this->queriesFor($admin);

        $this->assertLessThanOrEqual($small + 5, $large, "Staff Overview queries grew from {$small} to {$large} when 25 apprentices were added.");
    }
}
