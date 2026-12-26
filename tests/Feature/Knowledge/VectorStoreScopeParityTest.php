<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Knowledge\Vectors\PhpVectorStore;
use App\Knowledge\Vectors\SqliteVecStore;
use App\Models\KnowledgePage;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

/**
 * Scope and recall parity between the exact PHP cosine and the sqlite-vec
 * KNN (epic T5).
 *
 * Both stores are fed the same dataset (seeded through SqliteVecStore::
 * upsert, which writes the JSON column and the vec0 index) and the same
 * perimeter builders — mirroring SearchKnowledge::scopedPages(), which T7
 * will wire through the manager.
 *
 * Score tolerance: vec0 stores float32 vectors while PHP computes the
 * cosine in float64 from the JSON column, so scores agree within 1e-5
 * absolute (float32 rounding). Order is asserted on well-separated vectors
 * only: near-tied scores may swap under float32 rounding, exactly like two
 * equally-scored pages may swap under the PHP sort.
 *
 * The recall guard: the vec0 KNN window is bound to the workspace partition
 * and ignores the project perimeter. When out-of-scope pages fill the
 * window, a visible page ranked beyond it used to disappear silently; the
 * store must fall back to the exact cosine rather than lose it.
 */
class VectorStoreScopeParityTest extends TestCase
{
    use InteractsWithVec0;
    use RefreshDatabase;

    private const DIM = 3;

    /** Absolute score tolerance for float32 vs float64 cosine agreement. */
    private const SCORE_TOLERANCE = 1e-5;

    /** Query vector: cosine 1 with a page vector at angle 0. */
    private const QUERY = [1.0, 0.0, 0.0];

    private SqliteVecStore $sqlite;
    private PhpVectorStore $php;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('knowledge.embeddings.dimensions', self::DIM);
        $this->provisionVec0(self::DIM);

        $this->sqlite = new SqliteVecStore;
        $this->php = new PhpVectorStore;
    }

    protected function tearDown(): void
    {
        $this->dropVec0Table();

        parent::tearDown();
    }

    /**
     * A page vector at the given angle (degrees) from the query vector:
     * cosine similarity = cos(angle), well separated between pages.
     *
     * @return array<int, float>
     */
    private function vectorAt(float $degrees): array
    {
        $radians = deg2rad($degrees);

        return [cos($radians), sin($radians), 0.0];
    }

    /** @return array{0: User, 1: Workspace} */
    private function setupWorkspace(string $name = 'WS'): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => $name]);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    private function seedPage(Workspace $workspace, User $owner, ?Project $project, float $degrees, string $title): KnowledgePage
    {
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'project_id' => $project?->id,
            'last_editor_id' => $owner->id,
            'title' => $title,
        ]);

        $this->sqlite->upsert($page, $this->vectorAt($degrees));

        return $page->refresh();
    }

    /**
     * The perimeter builder, mirroring SearchKnowledge::scopedPages():
     * optional project restriction, the actor's project list, and the
     * transverse pages when the actor sees them. The workspace global
     * scope rides along through the WorkspaceContext.
     *
     * @param  list<string>|null  $scope
     * @return Builder<KnowledgePage>
     */
    private function scopedPages(?string $projectId, ?array $scope, bool $seesTransverse): Builder
    {
        return KnowledgePage::query()
            ->when($projectId !== null, fn (Builder $builder) => $builder->where('project_id', $projectId))
            ->when($scope !== null, fn (Builder $builder) => $builder->where(function (Builder $builder) use ($scope, $seesTransverse): void {
                $builder->whereIn('project_id', $scope);

                if ($seesTransverse) {
                    $builder->orWhereNull('project_id');
                }
            }));
    }

    /**
     * Assert both stores return the same ids in the same order, with scores
     * agreeing within the float32 tolerance.
     *
     * @param  Builder<KnowledgePage>  $builder
     * @return array<int, array{id: string, score: float}> the sqlite-vec results
     */
    private function assertParity(Builder $builder, int $limit, Workspace $workspace): array
    {
        $expected = $this->php->search(clone $builder, self::QUERY, $limit, $workspace->id);
        $actual = $this->sqlite->search(clone $builder, self::QUERY, $limit, $workspace->id);

        $this->assertSame(
            array_column($expected, 'id'),
            array_column($actual, 'id'),
            'sqlite-vec and PHP must return the same pages in the same order.',
        );

        foreach ($expected as $index => $row) {
            $this->assertEqualsWithDelta(
                $row['score'],
                $actual[$index]['score'],
                self::SCORE_TOLERANCE,
                "Score mismatch on page {$row['id']}.",
            );
        }

        return $actual;
    }

    /**
     * The shared dataset: projects A, B, C, one transverse page, one
     * soft-deleted page, and a very close page in another workspace.
     *
     * @return array{0: User, 1: Workspace, 2: Project, 3: Project, 4: Project, 5: array<string, KnowledgePage>}
     */
    private function seedDataset(): array
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $projectA = CreateProject::run($workspace, $owner, ['name' => 'A']);
        $projectB = CreateProject::run($workspace, $owner, ['name' => 'B']);
        $projectC = CreateProject::run($workspace, $owner, ['name' => 'C']);

        $pages = [
            'a1' => $this->seedPage($workspace, $owner, $projectA, 0, 'A1'),
            'a2' => $this->seedPage($workspace, $owner, $projectA, 50, 'A2'),
            'b1' => $this->seedPage($workspace, $owner, $projectB, 25, 'B1'),
            'b2' => $this->seedPage($workspace, $owner, $projectB, 75, 'B2'),
            'c1' => $this->seedPage($workspace, $owner, $projectC, 90, 'C1'),
            'c2' => $this->seedPage($workspace, $owner, $projectC, 120, 'C2'),
            't1' => $this->seedPage($workspace, $owner, null, 180, 'T1'),
        ];

        $pages['a3'] = $this->seedPage($workspace, $owner, $projectA, 10, 'A3 trashed');
        $pages['a3']->delete();

        [$otherOwner, $otherWorkspace] = $this->setupWorkspace('Other');
        $pages['x1'] = $this->seedPage($otherWorkspace, $otherOwner, null, 5, 'X1 foreign');

        // Back on the home workspace context for the searches.
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace, $projectA, $projectB, $projectC, $pages];
    }

    public function test_parity_on_the_workspace_scope(): void
    {
        [, $workspace, , , , $pages] = $this->seedDataset();

        // Trusted internal run: every active page of the workspace.
        $results = $this->assertParity($this->scopedPages(null, null, true), 10, $workspace);

        $this->assertSame(
            [$pages['a1']->id, $pages['b1']->id, $pages['a2']->id, $pages['b2']->id, $pages['c1']->id, $pages['c2']->id, $pages['t1']->id],
            array_column($results, 'id'),
        );
    }

    public function test_parity_on_a_single_project_scope(): void
    {
        [, $workspace, $projectA, , , $pages] = $this->seedDataset();

        $results = $this->assertParity($this->scopedPages($projectA->id, null, true), 10, $workspace);

        $this->assertSame([$pages['a1']->id, $pages['a2']->id], array_column($results, 'id'));
    }

    public function test_parity_on_a_project_list_scope_with_transverse_pages(): void
    {
        [, $workspace, $projectA, $projectB, , $pages] = $this->seedDataset();

        $results = $this->assertParity(
            $this->scopedPages(null, [$projectA->id, $projectB->id], true),
            10,
            $workspace,
        );

        $this->assertSame(
            [$pages['a1']->id, $pages['b1']->id, $pages['a2']->id, $pages['b2']->id, $pages['t1']->id],
            array_column($results, 'id'),
        );
    }

    public function test_parity_on_a_guest_scope_without_transverse_pages(): void
    {
        [, $workspace, $projectA, , , $pages] = $this->seedDataset();

        $results = $this->assertParity(
            $this->scopedPages(null, [$projectA->id], false),
            10,
            $workspace,
        );

        $this->assertSame([$pages['a1']->id, $pages['a2']->id], array_column($results, 'id'));
    }

    public function test_parity_excludes_soft_deleted_pages(): void
    {
        [, $workspace, , , , $pages] = $this->seedDataset();

        $results = $this->assertParity($this->scopedPages(null, null, true), 50, $workspace);

        $this->assertNotContains($pages['a3']->id, array_column($results, 'id'));
        $this->assertCount(7, $results);
    }

    public function test_parity_at_limits_1_10_50(): void
    {
        [, $workspace, , , , $pages] = $this->seedDataset();

        $limited = $this->assertParity($this->scopedPages(null, null, true), 1, $workspace);
        $this->assertSame([$pages['a1']->id], array_column($limited, 'id'));

        $this->assertCount(7, $this->assertParity($this->scopedPages(null, null, true), 10, $workspace));
        $this->assertCount(7, $this->assertParity($this->scopedPages(null, null, true), 50, $workspace));
    }

    public function test_no_page_leaks_from_another_workspace(): void
    {
        [, $workspace, , , , $pages] = $this->seedDataset();

        $results = $this->assertParity($this->scopedPages(null, null, true), 50, $workspace);

        $this->assertNotContains($pages['x1']->id, array_column($results, 'id'));
    }

    public function test_recalls_the_visible_page_crowded_out_by_out_of_scope_decoys(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $visible = CreateProject::run($workspace, $owner, ['name' => 'Visible']);
        $decoys = CreateProject::run($workspace, $owner, ['name' => 'Decoys']);

        // The ticket's reproduction: with limit 1 the KNN window is
        // 1 x oversample(25) = 25 rows. 25 out-of-scope decoys closer than
        // the only visible page occupy the whole window; the target ranks
        // 26th and used to be lost silently.
        $target = $this->seedPage($workspace, $owner, $visible, 90, 'Target');
        for ($i = 0; $i < 25; $i++) {
            $this->seedPage($workspace, $owner, $decoys, 1 + $i * 0.1, "Decoy {$i}");
        }

        $perimeter = $this->scopedPages($visible->id, null, true);

        $expected = $this->php->search(clone $perimeter, self::QUERY, 1, $workspace->id);
        $this->assertSame([$target->id], array_column($expected, 'id'));

        $results = $this->assertParity($perimeter, 1, $workspace);

        $this->assertSame([$target->id], array_column($results, 'id'));
    }

    public function test_recalls_visible_pages_when_the_window_is_crowded_at_higher_limits(): void
    {
        config()->set('knowledge.vectors.sqlite_vec.oversample', 3);

        [$owner, $workspace] = $this->setupWorkspace();

        $visible = CreateProject::run($workspace, $owner, ['name' => 'Visible']);
        $decoys = CreateProject::run($workspace, $owner, ['name' => 'Decoys']);

        // limit 10 x oversample 3 = 30 candidates; 30 closer decoys fill the
        // window and the 3 visible pages rank beyond it.
        $targets = [
            $this->seedPage($workspace, $owner, $visible, 90, 'Target 1'),
            $this->seedPage($workspace, $owner, $visible, 120, 'Target 2'),
            $this->seedPage($workspace, $owner, $visible, 150, 'Target 3'),
        ];
        for ($i = 0; $i < 30; $i++) {
            $this->seedPage($workspace, $owner, $decoys, 1 + $i * 0.1, "Decoy {$i}");
        }

        $results = $this->assertParity($this->scopedPages($visible->id, null, true), 10, $workspace);

        $this->assertSame(array_column($targets, 'id'), array_column($results, 'id'));
    }

    public function test_the_recall_fallback_still_excludes_the_other_workspace(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $visible = CreateProject::run($workspace, $owner, ['name' => 'Visible']);
        $decoys = CreateProject::run($workspace, $owner, ['name' => 'Decoys']);

        $target = $this->seedPage($workspace, $owner, $visible, 90, 'Target');
        for ($i = 0; $i < 25; $i++) {
            $this->seedPage($workspace, $owner, $decoys, 1 + $i * 0.1, "Decoy {$i}");
        }

        // A foreign page closer than everything, in the other workspace.
        [$otherOwner, $otherWorkspace] = $this->setupWorkspace('Other');
        $foreign = $this->seedPage($otherWorkspace, $otherOwner, null, 0, 'Foreign');
        app(WorkspaceContext::class)->set($workspace);

        $results = $this->assertParity($this->scopedPages($visible->id, null, true), 1, $workspace);

        $this->assertSame([$target->id], array_column($results, 'id'));
        $this->assertNotContains($foreign->id, array_column($results, 'id'));
    }

    public function test_a_stale_vec0_entry_whose_json_embedding_was_nulled_is_excluded_like_php(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $project = CreateProject::run($workspace, $owner, ['name' => 'P']);
        $keep = $this->seedPage($workspace, $owner, $project, 0, 'Keep');
        $stale = $this->seedPage($workspace, $owner, $project, 25, 'Stale');

        // Simulate a JSON/vec0 divergence (a forget() not yet wired, T6):
        // the JSON column is nulled but the vec0 entry survives.
        DB::table('knowledge_pages')->where('id', $stale->id)->update([
            'embedding' => null,
            'embedded_at' => null,
        ]);

        $results = $this->assertParity($this->scopedPages($project->id, null, true), 10, $workspace);

        $this->assertSame([$keep->id], array_column($results, 'id'));
    }
}
