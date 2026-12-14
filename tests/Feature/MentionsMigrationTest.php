<?php

namespace Tests\Feature;

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;
use Tests\TestCase;

/**
 * The mentions moved from a comment-only table to a polymorphic one.
 * These tests rebuild the legacy table on the migrated schema, populate
 * it the way the comment sync wrote it, run the migration object directly
 * and verify that nothing is lost.
 */
class MentionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_FILE = '2026_12_13_100000_create_mentions_table.php';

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

    /**
     * Rebuild the legacy table exactly as its create migration shaped
     * it, on the already migrated schema.
     */
    private function recreateLegacyTable(): void
    {
        Schema::create('comment_mentions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('workspace_id');
            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->ulid('comment_id');
            $table->foreign('comment_id')->references('id')->on('comments')->cascadeOnDelete();
            $table->foreignId('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('type', 10);
            $table->ulid('project_id')->nullable();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['comment_id', 'user_id']);
            $table->index(['workspace_id', 'user_id', 'read_at']);
        });
    }

    /**
     * Three legacy rows on one comment, written raw: an unread user
     * mention, and two project mentions — one read, one unread. The
     * legacy uniqueness on (comment, user) leaves one row per recipient,
     * so every row names another account.
     *
     * @return array{0: Comment, 1: User, 2: User}
     */
    private function seedLegacyRows(User $owner, Workspace $workspace, Project $project): array
    {
        $issue = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Bug du formulaire']);
        $comment = $issue->comments()->create(['author_id' => $owner->id, 'body' => '@alice @site-vitrine']);
        $alice = User::factory()->create(['name' => 'Alice', 'handle' => 'alice']);
        $bob = User::factory()->create(['name' => 'Bob', 'handle' => 'bob']);
        $carol = User::factory()->create(['name' => 'Carol', 'handle' => 'carol']);

        $this->recreateLegacyTable();

        DB::table('comment_mentions')->insert([
            [
                'id' => '01KZZZZZZZZZZZZZZZZZZZZZ01',
                'workspace_id' => $workspace->id,
                'comment_id' => $comment->id,
                'user_id' => $alice->id,
                'type' => 'user',
                'project_id' => null,
                'read_at' => null,
                'created_at' => '2026-11-20 08:00:00',
                'updated_at' => '2026-11-20 08:00:00',
            ],
            [
                'id' => '01KZZZZZZZZZZZZZZZZZZZZZ02',
                'workspace_id' => $workspace->id,
                'comment_id' => $comment->id,
                'user_id' => $bob->id,
                'type' => 'project',
                'project_id' => $project->id,
                'read_at' => '2026-11-21 08:15:30',
                'created_at' => '2026-11-20 08:00:05',
                'updated_at' => '2026-11-21 08:15:30',
            ],
            [
                'id' => '01KZZZZZZZZZZZZZZZZZZZZZ03',
                'workspace_id' => $workspace->id,
                'comment_id' => $comment->id,
                'user_id' => $carol->id,
                'type' => 'project',
                'project_id' => $project->id,
                'read_at' => null,
                'created_at' => '2026-11-20 08:00:05',
                'updated_at' => '2026-11-20 08:00:05',
            ],
        ]);

        return [$comment, $alice, $bob];
    }

    /**
     * The carried values of a row, column for column.
     *
     * @return array<string, mixed>
     */
    private function carriedValues(stdClass $row): array
    {
        return [
            'id' => $row->id,
            'workspace_id' => $row->workspace_id,
            'user_id' => $row->user_id,
            'type' => $row->type,
            'project_id' => $row->project_id,
            'read_at' => $row->read_at,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    private function runMigration(): void
    {
        $migration = include database_path('migrations/'.self::MIGRATION_FILE);
        $migration->up();
    }

    public function test_migration_backfills_existing_comment_mentions_without_data_loss(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        [$comment, $alice, $bob] = $this->seedLegacyRows($owner, $workspace, $project);

        $legacy = DB::table('comment_mentions')->orderBy('id')->get()->map(fn (stdClass $row): array => $this->carriedValues($row))->all();

        $this->runMigration();

        $carried = DB::table('mentions')->orderBy('id')->get();

        // Every row, every value: identifiers, types, read state, dates.
        $this->assertCount(3, $carried);
        $this->assertEquals($legacy, $carried->map(fn (stdClass $row): array => $this->carriedValues($row))->all());

        foreach ($carried as $row) {
            $this->assertSame('comment', $row->mentionable_type, 'A short source alias, never a class name');
            $this->assertSame($comment->id, $row->mentionable_id);
            $this->assertEquals($owner->id, $row->author_id, 'The comment author is the one who mentioned');
        }

        $this->assertEquals($alice->id, $carried[0]->user_id);
        $this->assertNull($carried[0]->read_at);
        $this->assertEquals($bob->id, $carried[1]->user_id);
        $this->assertSame('project', $carried[1]->type);
        $this->assertSame($project->id, $carried[1]->project_id);
        $this->assertSame('2026-11-21 08:15:30', $carried[1]->read_at);
        $this->assertFalse(Schema::hasTable('comment_mentions'));
    }

    public function test_the_carried_rows_answer_through_the_comment_relation(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        [$comment] = $this->seedLegacyRows($owner, $workspace, $project);

        $this->runMigration();

        $mentions = Comment::query()->findOrFail($comment->id)->mentions()->get()->sortBy('id')->values();

        $this->assertCount(3, $mentions);
        $this->assertSame('comment', $mentions[0]->mentionable_type);
        $this->assertSame(['user', 'project', 'project'], $mentions->map(fn ($mention): string => $mention->type->value)->all());
    }

    public function test_migration_drops_the_legacy_table_even_when_empty(): void
    {
        $this->setupWorkspace();
        $this->recreateLegacyTable();

        $this->runMigration();

        $this->assertTrue(Schema::hasTable('mentions'));
        $this->assertFalse(Schema::hasTable('comment_mentions'));
        $this->assertDatabaseCount('mentions', 0);
    }

    public function test_migration_is_a_no_op_when_ran_twice(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $this->seedLegacyRows($owner, $workspace, $project);

        $this->runMigration();
        $this->runMigration();

        $this->assertDatabaseCount('mentions', 3);
        $this->assertFalse(Schema::hasTable('comment_mentions'));
    }

    public function test_migration_down_restores_the_comment_mentions_table(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        [$comment, , $bob] = $this->seedLegacyRows($owner, $workspace, $project);

        $this->runMigration();

        $migration = include database_path('migrations/'.self::MIGRATION_FILE);
        $migration->down();

        $this->assertFalse(Schema::hasTable('mentions'));
        $this->assertDatabaseCount('comment_mentions', 3);
        $this->assertDatabaseHas('comment_mentions', [
            'id' => '01KZZZZZZZZZZZZZZZZZZZZZ02',
            'comment_id' => $comment->id,
            'user_id' => $bob->id,
            'type' => 'project',
            'project_id' => $project->id,
            'read_at' => '2026-11-21 08:15:30',
        ]);
    }
}
