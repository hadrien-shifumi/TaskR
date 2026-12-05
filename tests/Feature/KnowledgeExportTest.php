<?php

namespace Tests\Feature;

use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\KnowledgePage;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PdfText;
use Tests\TestCase;

/**
 * The download of a project's knowledge base as a PDF. The contract of the
 * route is read on the response; the structure of the file is read back
 * from the PDF text itself (PdfText): a page missing from the export, a
 * trashed page leaking in, or a glossary printed twice all show there.
 */
class KnowledgeExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Knowledge pages vectorize asynchronously: the job never runs here.
        Queue::fake();

        // The file name and the cover carry the extraction date.
        $this->travelTo(new CarbonImmutable('2026-12-05 10:00:00', 'UTC'));
        $this->app->setLocale('fr');
    }

    /**
     * A workspace whose first project owns a nested tree, a glossary page,
     * a trashed page; plus a second project and a transverse page.
     *
     * @return array{0: User, 1: Workspace, 2: Project, 3: Project, 4: KnowledgePage, 5: KnowledgePage, 6: KnowledgePage}
     */
    private function setupWorkspaceWithPages(): array
    {
        $owner = User::factory()->create(['locale' => 'fr']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'Studio Nova']);
        app(WorkspaceContext::class)->set($workspace);

        $alpha = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);
        $beta = CreateProject::run($workspace, $owner, ['name' => 'Autre projet']);

        $page = fn (string $title, string $body, array $attributes = []) => CreateKnowledgePage::run($workspace, $owner, [
            'title' => $title,
            'body' => $body,
            'project_id' => $alpha->id,
            ...$attributes,
        ]);

        $zebra = $page('Zèbre', 'Le corps du zèbre.');
        $alphaRoot = $page('Alpha', 'Le corps alpha.');
        $page('Bêta', 'Le corps bêta.', ['parent_id' => $alphaRoot->id]);
        $middle = $page('Milieu', 'Le corps du milieu.', ['parent_id' => $alphaRoot->id]);
        $page('Feuille', 'Le corps de la feuille, profondément imbriqué.', ['parent_id' => $middle->id]);
        $glossary = $page('Lexique métier', 'MARKER-LEXIQUE : le vocabulaire du métier.', ['parent_id' => $alphaRoot->id]);

        $trashed = $page('Corbeille', 'MARKER-CORBEILLE : le corps oublié.');
        $trashed->delete();

        $pageBeta = CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Page Bêta', 'body' => 'MARKER-AUTRE-PROJET : le corps de l\'autre projet.', 'project_id' => $beta->id,
        ]);
        CreateKnowledgePage::run($workspace, $owner, [
            'title' => 'Page transverse', 'body' => 'MARKER-TRANSVERSE : le corps transverse.',
        ]);

        return [$owner, $workspace, $alpha, $beta, $glossary, $pageBeta, $zebra];
    }

    /**
     * A member (or guest) of the workspace, on the given project teams.
     *
     * @param  list<string>  $teamProjectIds
     */
    private function memberOf(Workspace $workspace, string $role, array $teamProjectIds = []): User
    {
        $user = User::factory()->create(['locale' => 'fr']);
        Membership::create(['user_id' => $user->id, 'workspace_id' => $workspace->id, 'role' => $role]);

        foreach ($teamProjectIds as $projectId) {
            ProjectMember::create(['project_id' => $projectId, 'user_id' => $user->id, 'role' => 'member']);
        }

        return $user;
    }

    /**
     * The sheets of the PDF carried by a response.
     *
     * @return list<string>
     */
    private function sheetsDownloaded(User $user, string $projectId): array
    {
        $response = $this->actingAs($user)->get(route('knowledge.export', ['project' => $projectId]));

        $response->assertOk();

        return PdfText::sheets($response->streamedContent());
    }

    /**
     * The entries of the summary, as "title · sheet", in printed order.
     *
     * @param  list<string>  $sheets
     * @return list<string>
     */
    private function summary(array $sheets, string $heading = 'Sommaire'): array
    {
        foreach ($sheets as $sheet) {
            $lines = explode("\n", $sheet);
            $at = array_search($heading, $lines, true);

            if ($at === false) {
                continue;
            }

            $entries = [];

            for ($i = $at + 1; $i < count($lines); $i++) {
                if (preg_match('~^(.+) (\d+)$~u', $lines[$i], $match) !== 1) {
                    break;
                }

                $entries[] = $match[1].' · '.$match[2];
            }

            return $entries;
        }

        $this->fail("The document carries no summary headed « {$heading} ».");
    }

    // ── Access ───────────────────────────────────────────────────────────

    public function test_export_requires_authentication(): void
    {
        $this->get(route('knowledge.export', ['project' => '01HXYPAGE0000000000000000A']))
            ->assertRedirect(route('login'));
    }

    public function test_export_route_is_not_captured_by_the_page_route(): void
    {
        // A static segment ahead of /knowledge/{page}: "export" is never
        // taken for a page id.
        $this->assertSame('/knowledge/export', parse_url(route('knowledge.export'), PHP_URL_PATH));
    }

    public function test_export_refuses_a_missing_or_transverse_project(): void
    {
        [$owner] = $this->setupWorkspaceWithPages();

        // The scope is mandatory, and cannot be the transverse sentinel.
        $this->actingAs($owner)->getJson(route('knowledge.export'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['project']);

        $this->actingAs($owner)->getJson(route('knowledge.export', ['project' => 'transverse']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['project']);
    }

    public function test_export_answers_not_found_for_an_unknown_project(): void
    {
        [$owner] = $this->setupWorkspaceWithPages();

        $this->actingAs($owner)
            ->getJson(route('knowledge.export', ['project' => '01HXYPAGE0000000000000000Z']))
            ->assertNotFound();
    }

    public function test_export_is_invisible_for_a_member_without_access_to_the_project(): void
    {
        [$owner, $workspace, $alpha, $beta] = $this->setupWorkspaceWithPages();

        // A member who sits on no team of the project gets the answer of a
        // project that does not exist — never a confirmation it exists.
        $member = $this->memberOf($workspace, 'member', [$beta->id]);

        $response = $this->actingAs($member)->get(route('knowledge.export', ['project' => $alpha->id]));

        $response->assertNotFound();
        $this->assertStringNotContainsString('MARKER-', $response->getContent());
        $this->assertNull($response->headers->get('Content-Disposition'), 'No file is handed over.');
    }

    public function test_export_serves_a_guest_the_project_of_its_team_only(): void
    {
        [$owner, $workspace, , $beta] = $this->setupWorkspaceWithPages();

        $guest = $this->memberOf($workspace, 'guest', [$beta->id]);

        $sheets = $this->sheetsDownloaded($guest, $beta->id);

        // The guest reads the same pages as the project's scope filter: the
        // ones of its team, nothing else.
        $this->assertStringContainsString('MARKER-AUTRE-PROJET', implode("\n", $sheets));
        $this->assertStringNotContainsString('MARKER-LEXIQUE', implode("\n", $sheets));
        $this->assertStringNotContainsString('MARKER-TRANSVERSE', implode("\n", $sheets));
        $this->assertSame(['Page Bêta · 3'], $this->summary($sheets));
    }

    public function test_export_stays_inside_the_current_workspace(): void
    {
        [$owner, $workspace] = $this->setupWorkspaceWithPages();

        // A project of another workspace is out of reach, by its id alone.
        $stranger = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($stranger, ['name' => 'Autre espace']);
        app(WorkspaceContext::class)->set($otherWorkspace);
        $foreignProject = CreateProject::run($otherWorkspace, $stranger, ['name' => 'Projet étranger']);
        CreateKnowledgePage::run($otherWorkspace, $stranger, [
            'title' => 'Page étrangère', 'body' => 'MARKER-ETRANGER : le corps étranger.', 'project_id' => $foreignProject->id,
        ]);
        app(WorkspaceContext::class)->set($workspace);

        $response = $this->actingAs($owner)->get(route('knowledge.export', ['project' => $foreignProject->id]));

        $response->assertNotFound();
        $this->assertStringNotContainsString('MARKER-ETRANGER', $response->getContent());
        $this->assertStringNotContainsString('Projet étranger', $response->getContent());
    }

    public function test_export_serves_the_file_to_a_json_accepting_client(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        // The UI download channel fetches with a JSON accept header: the
        // file must be served as-is, never reinterpreted as JSON.
        $response = $this->actingAs($owner)->getJson(route('knowledge.export', ['project' => $alpha->id]));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    // ── The file ─────────────────────────────────────────────────────────

    public function test_export_downloads_a_valid_pdf_named_after_the_project_and_the_date(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $response = $this->actingAs($owner)->get(route('knowledge.export', ['project' => $alpha->id]));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString(
            'filename=base-connaissance-site-vitrine-2026-12-05.pdf',
            (string) $response->headers->get('Content-Disposition'),
        );
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_export_names_the_file_after_a_readable_version_of_the_project(): void
    {
        [$owner, $workspace] = $this->setupWorkspaceWithPages();

        $accented = CreateProject::run($workspace, $owner, ['name' => 'Projet Élite & Co']);
        CreateKnowledgePage::run($workspace, $owner, ['title' => 'Une page', 'body' => 'Corps.', 'project_id' => $accented->id]);
        $unsluggable = CreateProject::run($workspace, $owner, ['name' => 'プロジェクト']);
        CreateKnowledgePage::run($workspace, $owner, ['title' => '別のページ', 'body' => '本文。', 'project_id' => $unsluggable->id]);

        $name = fn (string $projectId): string => (string) $this->actingAs($owner)
            ->get(route('knowledge.export', ['project' => $projectId]))
            ->headers->get('Content-Disposition');

        $this->assertStringContainsString('filename=base-connaissance-projet-elite-co-2026-12-05.pdf', $name($accented->id));

        // A name with nothing slugifiable falls back on the end of the
        // identifier: two such projects never share a file name.
        $this->assertMatchesRegularExpression(
            '~filename=base-connaissance-projet-[0-9a-z]{6}-2026-12-05\.pdf~',
            $name($unsluggable->id),
        );
    }

    public function test_export_carries_exactly_one_section_per_live_page_in_the_tree_order(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $pdf = $this->actingAs($owner)->get(route('knowledge.export', ['project' => $alpha->id]))->streamedContent();
        $sheets = PdfText::sheets($pdf);

        // Six live pages in the project: six summary entries, each a link
        // to its section — the glossary leads as the introduction, then
        // the tree, roots first, siblings alphabetically.
        $this->assertSame(
            ['Lexique métier · 2', 'Alpha · 4', 'Bêta · 5', 'Milieu · 6', 'Feuille · 7', 'Zèbre · 8'],
            $this->summary($sheets),
        );
        $this->assertSame(6, preg_match_all('~/Subtype\s*/Link~', $pdf));

        // Each entry points at the sheet where its page really starts, and
        // the deeply nested page carries its whole path.
        foreach (['Lexique métier', 'Alpha', 'Bêta', 'Milieu', 'Feuille', 'Zèbre'] as $title) {
            $this->assertContains($title, explode("\n", $sheets[$this->sheetOf($sheets, $title)]), "« {$title} » must start its own sheet.");
        }
        $this->assertStringContainsString('Site vitrine › Alpha › Milieu', $sheets[6]);
        $this->assertStringContainsString('Le corps de la feuille, profondément imbriqué.', $sheets[6]);
    }

    /**
     * The sheet (0-based) carrying a line.
     *
     * @param  list<string>  $sheets
     */
    private function sheetOf(array $sheets, string $title): int
    {
        foreach ($sheets as $index => $sheet) {
            if (in_array($title, explode("\n", $sheet), true)) {
                return $index;
            }
        }

        $this->fail("No sheet carries the line « {$title} ».");
    }

    public function test_export_leaves_out_the_trashed_transverse_and_other_projects_pages(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $all = implode("\n", $this->sheetsDownloaded($owner, $alpha->id));

        $this->assertStringContainsString('MARKER-LEXIQUE', $all);
        $this->assertStringContainsString('Le corps du zèbre.', $all);

        $this->assertStringNotContainsString('MARKER-CORBEILLE', $all);
        $this->assertStringNotContainsString('Corbeille', $all);
        $this->assertStringNotContainsString('MARKER-TRANSVERSE', $all);
        $this->assertStringNotContainsString('MARKER-AUTRE-PROJET', $all);
        $this->assertStringNotContainsString('Page Bêta', $all);
    }

    public function test_export_prints_the_cover_the_glossary_and_numbered_sheets(): void
    {
        [$owner, , $alpha] = $this->setupWorkspaceWithPages();

        $sheets = $this->sheetsDownloaded($owner, $alpha->id);

        // Cover: project, workspace, page count, extraction date.
        $this->assertStringContainsString('Site vitrine', $sheets[0]);
        $this->assertStringContainsString('Studio Nova', $sheets[0]);
        $this->assertStringContainsString('6 pages de connaissance exportées', $sheets[0]);
        $this->assertStringContainsString('5 décembre 2026', $sheets[0]);

        // The glossary opens the document, once, and is not repeated in
        // the body.
        $this->assertStringContainsString('LEXIQUE', $sheets[1]);
        $this->assertSame(1, preg_match_all('~MARKER-LEXIQUE~', implode("\n", $sheets)));

        // Every sheet carries the running header and its number.
        foreach ($sheets as $index => $sheet) {
            $rank = $index + 1;

            $this->assertStringContainsString('Site vitrine — Base de connaissance', $sheet);
            $this->assertStringContainsString("Page {$rank} sur ".count($sheets), $sheet);
        }
    }

    public function test_export_goes_without_a_glossary_when_no_page_qualifies(): void
    {
        [$owner, , , $beta] = $this->setupWorkspaceWithPages();

        $sheets = $this->sheetsDownloaded($owner, $beta->id);

        $this->assertStringNotContainsString('LEXIQUE', implode("\n", $sheets));
        $this->assertSame(['Page Bêta · 3'], $this->summary($sheets));
    }

    public function test_export_prints_the_document_in_the_language_of_the_user(): void
    {
        [$owner, $workspace, $alpha] = $this->setupWorkspaceWithPages();

        $english = $this->memberOf($workspace, 'member', [$alpha->id]);
        $english->update(['locale' => 'en']);

        $all = implode("\n", $this->sheetsDownloaded($english, $alpha->id));

        $this->assertStringContainsString('Knowledge base', $all);
        $this->assertStringContainsString('6 knowledge pages exported', $all);
        $this->assertStringContainsString('December 5, 2026', $all);
        $this->assertStringContainsString('GLOSSARY', $all);
        $this->assertStringContainsString('Page 1 of 8', $all);
        $this->assertSame(
            ['Lexique métier · 2', 'Alpha · 4', 'Bêta · 5', 'Milieu · 6', 'Feuille · 7', 'Zèbre · 8'],
            $this->summary(PdfText::sheets($this->actingAs($english)->get(route('knowledge.export', ['project' => $alpha->id]))->streamedContent()), 'Contents'),
        );

        // In French.
        $french = implode("\n", $this->sheetsDownloaded($owner, $alpha->id));

        $this->assertStringContainsString('Base de connaissance', $french);
        $this->assertStringContainsString('6 pages de connaissance exportées', $french);
        $this->assertStringContainsString('LEXIQUE', $french);
        $this->assertStringContainsString('Page 1 sur 8', $french);
    }

    // ── The refusal ──────────────────────────────────────────────────────

    public function test_export_refuses_a_project_without_pages_with_a_localized_message(): void
    {
        [$owner, $workspace] = $this->setupWorkspaceWithPages();

        $empty = CreateProject::run($workspace, $owner, ['name' => 'Projet vide']);

        // Never a PDF without content: the refusal follows the standard
        // validation contract, so the download channel reads its message.
        $this->actingAs($owner)
            ->getJson(route('knowledge.export', ['project' => $empty->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['project']);

        $this->assertSame(
            "Ce projet ne contient encore aucune page de connaissance : il n'y a rien à exporter.",
            $this->actingAs($owner)->getJson(route('knowledge.export', ['project' => $empty->id]))->json('errors.project.0'),
        );

        $english = $this->memberOf($workspace, 'member', [$empty->id]);
        $english->update(['locale' => 'en']);

        $this->assertSame(
            'This project holds no knowledge page yet: there is nothing to export.',
            $this->actingAs($english)->getJson(route('knowledge.export', ['project' => $empty->id]))->json('errors.project.0'),
        );
    }

    public function test_export_refusal_of_a_project_whose_pages_are_all_in_the_trash(): void
    {
        [$owner, $workspace] = $this->setupWorkspaceWithPages();

        $project = CreateProject::run($workspace, $owner, ['name' => 'Projet vidé']);
        CreateKnowledgePage::run($workspace, $owner, ['title' => 'Partie', 'body' => 'Corps.', 'project_id' => $project->id])->delete();

        $this->actingAs($owner)
            ->getJson(route('knowledge.export', ['project' => $project->id]))
            ->assertStatus(422);
    }
}
