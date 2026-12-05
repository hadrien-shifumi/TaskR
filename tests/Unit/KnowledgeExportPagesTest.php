<?php

namespace Tests\Unit;

use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\KnowledgePage;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\KnowledgeExportPages;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The pages of one project, in the order a document reads them: roots
 * first, children in depth, siblings alphabetically — the order of the
 * tree in the sidebar.
 */
class KnowledgeExportPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Workspace $workspace;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        // Knowledge pages vectorize asynchronously: the job never runs here.
        Queue::fake();

        $this->owner = User::factory()->create();
        $this->workspace = CreateWorkspace::run($this->owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($this->workspace);
        $this->project = CreateProject::run($this->workspace, $this->owner, ['name' => 'Site vitrine']);
    }

    /**
     * @param  array{parent_id?: string|null, project_id?: string|null}  $attributes
     */
    private function page(string $title, string $body = 'Corps', array $attributes = []): KnowledgePage
    {
        return CreateKnowledgePage::run($this->workspace, $this->owner, [
            'title' => $title,
            'body' => $body,
            'project_id' => $this->project->id,
            ...$attributes,
        ]);
    }

    public function test_lists_the_pages_depth_first_roots_first_and_siblings_alphabetically(): void
    {
        $zebra = $this->page('Zèbre');
        $alpha = $this->page('Alpha');
        $middle = $this->page('Milieu', body: 'Corps du milieu', attributes: ['parent_id' => $alpha->id]);
        $beta = $this->page('Bêta', attributes: ['parent_id' => $alpha->id]);
        $leaf = $this->page('Feuille', attributes: ['parent_id' => $middle->id]);
        $zebraChild = $this->page('Petit', attributes: ['parent_id' => $zebra->id]);

        $pages = KnowledgeExportPages::of($this->project);

        $this->assertSame(
            [$alpha->id, $beta->id, $middle->id, $leaf->id, $zebra->id, $zebraChild->id],
            array_column($pages, 'id'),
        );
        $this->assertSame(
            ['Alpha', 'Bêta', 'Milieu', 'Feuille', 'Zèbre', 'Petit'],
            array_column($pages, 'title'),
        );

        // Each page carries its current body and the pages above it, root
        // first — by title for the reader, by id for the document.
        $this->assertSame('Corps du milieu', $pages[2]['body']);
        $this->assertSame([], $pages[0]['ancestors']);
        $this->assertSame([], $pages[0]['ancestorIds']);
        $this->assertSame(['Alpha'], $pages[1]['ancestors']);
        $this->assertSame([$alpha->id], $pages[1]['ancestorIds']);
        $this->assertSame(['Alpha', 'Milieu'], $pages[3]['ancestors']);
        $this->assertSame([$alpha->id, $middle->id], $pages[3]['ancestorIds']);
        $this->assertSame(['Zèbre'], $pages[5]['ancestors']);
    }

    public function test_breaks_a_parent_cycle_without_losing_a_page(): void
    {
        // The application refuses such data; a document must still carry
        // every page rather than drop the whole loop silently.
        $first = $this->page('Première');
        $second = $this->page('Seconde', attributes: ['parent_id' => $first->id]);
        $first->forceFill(['parent_id' => $second->id])->saveQuietly();

        $this->assertSame(
            [$first->id, $second->id],
            array_column(KnowledgeExportPages::of($this->project), 'id'),
        );
    }

    public function test_excludes_the_trashed_pages(): void
    {
        $live = $this->page('Vivante', body: 'Corps actuel');
        $trashed = $this->page('Supprimée', body: 'Corps supprimé');
        $trashed->delete();

        $pages = KnowledgeExportPages::of($this->project);

        $this->assertSame([$live->id], array_column($pages, 'id'));
        $this->assertStringNotContainsString('Corps supprimé', json_encode($pages, JSON_UNESCAPED_UNICODE));
    }

    public function test_excludes_the_transverse_pages_and_the_other_projects_pages(): void
    {
        $own = $this->page('Du projet');

        CreateKnowledgePage::run($this->workspace, $this->owner, [
            'title' => 'Transverse', 'body' => 'Corps transverse',
        ]);

        $otherProject = CreateProject::run($this->workspace, $this->owner, ['name' => 'Autre projet']);
        CreateKnowledgePage::run($this->workspace, $this->owner, [
            'title' => 'Autre projet', 'body' => 'Corps autre projet', 'project_id' => $otherProject->id,
        ]);

        $this->assertSame([$own->id], array_column(KnowledgeExportPages::of($this->project), 'id'));
    }

    public function test_falls_back_to_the_root_for_a_page_whose_parent_left_the_project(): void
    {
        // A child whose parent is in the trash is still a live page of the
        // project: it is read at the root level, like the ZIP backup does.
        $parent = $this->page('Parent');
        $orphan = $this->page('Orpheline', attributes: ['parent_id' => $parent->id]);
        $parent->delete();

        $pages = KnowledgeExportPages::of($this->project);

        $this->assertSame([$orphan->id], array_column($pages, 'id'));
        $this->assertSame([], $pages[0]['ancestors']);
    }

    public function test_returns_an_empty_list_for_a_project_without_pages(): void
    {
        $this->assertSame([], KnowledgeExportPages::of($this->project));
    }

    public function test_reads_the_database_a_constant_number_of_times(): void
    {
        foreach (['A', 'B', 'C'] as $title) {
            $this->page($title);
        }

        DB::enableQueryLog();
        KnowledgeExportPages::of($this->project);
        $smallRun = count(DB::getQueryLog());

        foreach (['D', 'E', 'F', 'G', 'H'] as $title) {
            $this->page($title);
        }

        DB::flushQueryLog();
        KnowledgeExportPages::of($this->project);
        $biggerRun = count(DB::getQueryLog());

        // The breadcrumb of every page is resolved from the loaded set:
        // doubling the volume never adds a per-page lookup.
        $this->assertSame($smallRun, $biggerRun);
    }
}
