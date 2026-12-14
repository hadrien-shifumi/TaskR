<?php

namespace Tests\Feature;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Rows created while model events were bypassed (the demo seeder) can
 * still carry a null or blank handle. The backfill migration repairs
 * them in place: valid handles are untouched, the repaired ones respect
 * the per-workspace (projects) and global (users) uniqueness, and the
 * migration replays as a no-op.
 */
class BackfillHandlesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_FILE = '2026_12_14_100000_backfill_missing_handles.php';

    /**
     * @return array{0: User, 1: Workspace}
     */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create(['name' => 'Owner', 'handle' => 'owner']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    private function breakHandle(string $table, int|string $id, ?string $handle): void
    {
        // Raw write: the Eloquent hooks would regenerate the handle, while
        // the broken rows in real installations were written without one.
        DB::table($table)->where('id', $id)->update(['handle' => $handle]);
    }

    private function runMigration(): void
    {
        $migration = include database_path('migrations/'.self::MIGRATION_FILE);
        $migration->up();
    }

    public function test_backfill_migration_fills_missing_project_and_user_handles(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $healthy = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $nullHandle = CreateProject::run($workspace, $owner, ['name' => 'Projet Fantôme']);
        $blankHandle = CreateProject::run($workspace, $owner, ['name' => 'Projet Blanc']);
        $this->breakHandle('projects', $nullHandle->id, null);
        $this->breakHandle('projects', $blankHandle->id, '  ');
        $brokenUser = User::factory()->create(['name' => 'Alice']);
        $this->breakHandle('users', $brokenUser->id, '');

        $this->runMigration();

        $healthy->refresh();
        $nullHandle->refresh();
        $blankHandle->refresh();
        $brokenUser->refresh();

        $this->assertSame('site-vitrine', $healthy->handle, 'A valid handle stays untouched');
        $this->assertSame('projet-fantome', $nullHandle->handle);
        $this->assertSame('projet-blanc', $blankHandle->handle);
        $this->assertSame('alice', $brokenUser->handle);
    }

    public function test_backfill_migration_respects_uniqueness(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        // Distinct names (uniqueness) but the same slug: both handles
        // would collide on "doublon" once repaired.
        $first = CreateProject::run($workspace, $owner, ['name' => 'Doublon !']);
        $second = CreateProject::run($workspace, $owner, ['name' => 'Doublon ?']);
        $this->breakHandle('projects', $first->id, null);
        $this->breakHandle('projects', $second->id, null);
        $bobOne = User::factory()->create(['name' => 'Bob']);
        $bobTwo = User::factory()->create(['name' => 'Bob']);
        $this->breakHandle('users', $bobOne->id, null);
        $this->breakHandle('users', $bobTwo->id, null);

        $this->runMigration();

        $first->refresh();
        $second->refresh();
        $bobOne->refresh();
        $bobTwo->refresh();

        $this->assertNotSame($first->handle, $second->handle, 'Project handles stay unique per workspace');
        $this->assertNotSame($bobOne->handle, $bobTwo->handle, 'User handles stay globally unique');
        $this->assertSame('doublon', $first->handle);
        $this->assertSame('bob', $bobOne->handle);
    }

    public function test_backfill_migration_is_idempotent(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $ghost = CreateProject::run($workspace, $owner, ['name' => 'Projet Fantôme']);
        $this->breakHandle('projects', $ghost->id, null);

        $this->runMigration();
        $ghost->refresh();
        $firstRun = $ghost->handle;

        $this->runMigration();

        $ghost->refresh();
        $this->assertSame($firstRun, $ghost->handle);

        $this->assertSame(0, Project::withoutWorkspaceScope()
            ->where(fn ($query) => $query->whereNull('handle')->orWhere('handle', ''))
            ->count());
    }
}
