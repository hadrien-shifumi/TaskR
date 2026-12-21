<?php

namespace Tests\Feature;

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ExportUiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A workspace with one project and its owner.
     *
     * @return array{0: User, 1: Workspace, 2: Project}
     */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        return [$owner, $workspace, $project];
    }

    public function test_issues_page_offers_the_export_action_with_filtered_count(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();

        CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Un']);
        CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Deux']);

        // The page is client-rendered (no SSR): the export hooks live in the
        // built Issues/Index bundle, so assert them on the compiled source.
        $source = file_get_contents(resource_path('js/Pages/Issues/Index/index-page.tsx'));

        $this->assertStringContainsString('data-test="issues-export"', $source);
        $this->assertStringContainsString('data-test="issues-export-csv"', $source);
        $this->assertStringContainsString('data-test="issues-export-json"', $source);
        $this->assertStringContainsString('data-test="export-error"', $source);
        $this->assertStringContainsString("route('issues.export')", $source);

        // The trigger carries the filtered count: the server-provided total in
        // list view, the client-side board sum in kanban.
        $this->assertStringContainsString("t('issuesPage.export.button', { count: filteredTotal })", $source);

        // List view: the count the button shows is the filtered total prop.
        $this->actingAs($owner)
            ->get('/issues')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('total', 2)
                ->where('totalUnfiltered', 2));
    }

    public function test_kanban_view_feeds_the_export_count_from_board_totals(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();

        CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Un']);
        CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Deux']);

        // The kanban carries no `total` prop: the export count is summed
        // client-side from the column counts, which must therefore be exact.
        $this->actingAs($owner)
            ->get('/issues?view=kanban', [
                'X-Inertia-Partial-Component' => 'Issues/Index/index-page',
                'X-Inertia-Partial-Data' => 'projectBoards',
            ])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('total')
                ->where('projectBoards.0.columns.0.issuesCount', 2));
    }

    public function test_project_health_page_offers_a_time_entries_export_dialog(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();

        // Client-rendered page: the export hooks live in the page (the
        // pagebar trigger) and in its export-dialog component — assert
        // them across both sources.
        $source = file_get_contents(resource_path('js/Pages/Projects/Health/health-page.tsx'))
            .file_get_contents(resource_path('js/Pages/Projects/Health/components/health-export-dialog.tsx'));

        $this->assertStringContainsString('data-test="time-export"', $source);
        $this->assertStringContainsString('data-test="time-export-format"', $source);
        $this->assertStringContainsString('data-test="time-export-after"', $source);
        $this->assertStringContainsString('data-test="time-export-before"', $source);
        $this->assertStringContainsString('data-test="time-export-submit"', $source);
        $this->assertStringContainsString('data-test="export-error"', $source);
        $this->assertStringContainsString("route('time-entries.export')", $source);

        // The dialog sends the period bounds under the backend names.
        $this->assertStringContainsString('worked_after:', $source);
        $this->assertStringContainsString('worked_before:', $source);

        // The dialog is fed by the page props alone (the project id).
        $this->actingAs($owner)
            ->get(route('projects.health', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('project.id', $project->id));
    }

    public function test_the_download_helper_serves_files_and_surfaces_server_refusals(): void
    {
        // The download helper is the one file-delivery channel of the app:
        // Inertia visits cannot deliver files, so the export routes are
        // fetched directly, blob-handed to the browser, and the refusals
        // (beyond the row limit) are read from the 422 JSON body.
        $path = resource_path('js/lib/download-export.ts');
        $this->assertFileExists($path);

        $source = file_get_contents($path);

        $this->assertStringContainsString('URLSearchParams', $source);
        $this->assertStringContainsString('createObjectURL', $source);
        $this->assertStringContainsString('content-disposition', $source);
        $this->assertStringContainsString('errors', $source);

        // The refusal must be readable: a plain fetch declares
        // `Accept: */*`, which makes the server answer a redirect the
        // client cannot read — the JSON accept pins the 422 contract.
        $this->assertStringContainsString('application/json', $source);
    }

    public function test_knowledge_page_offers_a_pdf_export_request_for_a_project_scope(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();

        // Client-rendered page: the trigger lives in the page (pagebar),
        // the cherry-pick dialog and its form in its component — assert
        // them across both sources.
        $folder = resource_path('js/Pages/Knowledge/Index');
        $source = file_get_contents($folder.'/index-page.tsx')
            .file_get_contents($folder.'/components/index-export-dialog.tsx');

        $this->assertStringContainsString('data-test="knowledge-export-pdf"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-dialog"', $source);
        $this->assertStringContainsString('data-test="export-error"', $source);
        $this->assertStringContainsString("route('knowledge.export')", $source);

        // The button poses the dialog instead of posting straight away:
        // the dialog owns the request form — the scope rides the body,
        // the cherry-picked pages ride under the backend name.
        $this->assertStringContainsString('setExportDialogOpen(true)', $source);
        $this->assertStringContainsString(".post(route('knowledge.export')", $source);
        $this->assertStringContainsString('pages:', $source);

        // The selection tree: one checkbox row per page, the counter, the
        // select-all / deselect-all shortcuts, and a submit locked while
        // the request runs or the selection is empty.
        $this->assertStringContainsString('data-test="knowledge-export-page"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-count"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-select-all"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-deselect-all"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-submit"', $source);
        $this->assertStringContainsString('disabled={exportForm.processing || selected.size === 0}', $source);

        // The tree and the toggle rules ride the shared helpers: the whole
        // subtree follows a page, the ancestor chain completes a pick.
        $this->assertStringContainsString('buildTree(pages)', $source);
        $this->assertStringContainsString('descendantIdsOf(pages,', $source);

        // The request button stays locked while an export of the project is
        // pending or rendering, with the explanation beside it; the refusal
        // of an empty project surfaces through the Inertia error bag.
        $this->assertStringContainsString('exportInProgress', $source);
        $this->assertStringContainsString("t('knowledge.export.inProgress')", $source);
        $this->assertStringContainsString('<FlashBanner />', $source);
        $this->assertStringContainsString("t('knowledge.export.button')", $source);

        // The scope a project page feeds the action is the one the sidebar
        // filter already carries.
        $this->actingAs($owner)
            ->get(route('knowledge.index', ['project' => $project->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('projectFilter', $project->id)
                ->has('projects', 1)
                ->where('projects.0.id', $project->id));
    }

    public function test_knowledge_page_sources_wire_the_exports_panel(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();

        // Client-rendered page: the panel, its delete dialog and the
        // helpers live in sibling files — assert them across the sources.
        $folder = resource_path('js/Pages/Knowledge/Index');
        $source = file_get_contents($folder.'/index-page.tsx')
            .file_get_contents($folder.'/components/index-exports-panel.tsx')
            .file_get_contents($folder.'/components/index-export-delete-dialog.tsx')
            .file_get_contents($folder.'/index-methods.ts');

        $this->assertStringContainsString('data-test="knowledge-exports-panel"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-row"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-download"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-delete"', $source);
        $this->assertStringContainsString('data-test="knowledge-export-progress"', $source);
        $this->assertStringContainsString('data-test="confirm-delete-export"', $source);

        // The deletion rides the dedicated endpoint, the download rides the
        // blob helper (the only channel the browser can capture in E2E).
        $this->assertStringContainsString("route('knowledge.export.delete'", $source);
        $this->assertStringContainsString('downloadExport(', $source);

        // The panel refreshes only the exports prop while an export runs:
        // the rest of the shell stays behind.
        $this->assertStringContainsString("router.reload({ only: ['exports']", $source);

        // The request button is locked while an export of the project is
        // pending or rendering, with the explanation beside it.
        $this->assertStringContainsString('exportInProgress', $source);
        $this->assertStringContainsString("t('knowledge.export.inProgress')", $source);

        // A project scope without any export yet: the key exists, empty —
        // the panel renders with its empty state.
        $this->actingAs($owner)
            ->get(route('knowledge.index', ['project' => $project->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('exports', 0));
    }

    public function test_the_export_texts_exist_in_french_and_english(): void
    {
        $needles = [
            'fr' => [
                'button: "Exporter ({{count}})"',
                'failed: "L\'export a échoué. Réessayez."',
                'button: "Exporter le temps"',
                'workedAfter: "Du"',
                'workedBefore: "Au"',
                'button: "Exporter en PDF"',
                'title: "Exports PDF"',
                'pending: "En préparation"',
                'rendering: "Génération en cours"',
                'ready: "Prêt"',
                'failed: "Échec"',
                'progress: "{{done}} / {{total}} sections"',
                'inProgress: "Un export est déjà en cours"',
                'download: "Télécharger"',
                'downloadError: "Le téléchargement a échoué."',
                'delete: "Supprimer"',
                'deleteTitle: "Supprimer cet export ?"',
                'deleteBody: "Le fichier PDF sera définitivement supprimé."',
                'confirmDelete: "Supprimer"',
                'empty: "Aucun export pour ce projet."',
                'requestedAt: "Demandé {{date}}"',
                'dialogTitle: "Exporter la base de connaissance"',
                'dialogDescription: "Choisis les pages à embarquer dans le PDF. Une sous-page suit toujours sa page parente."',
                'selectAll: "Tout sélectionner"',
                'deselectAll: "Tout désélectionner"',
                'selectedCount: "{{selected}} / {{total}} pages"',
                'submit: "Lancer l\'export"',
                'emptyPages: "Ce projet ne contient encore aucune page."',
            ],
            'en' => [
                'button: "Export ({{count}})"',
                'failed: "The export failed. Please try again."',
                'button: "Export time"',
                'workedAfter: "From"',
                'workedBefore: "To"',
                'button: "Export as PDF"',
                'title: "PDF exports"',
                'pending: "Preparing"',
                'rendering: "Generating"',
                'ready: "Ready"',
                'failed: "Failed"',
                'progress: "{{done}} / {{total}} sections"',
                'inProgress: "An export is already in progress"',
                'download: "Download"',
                'downloadError: "The download failed."',
                'delete: "Delete"',
                'deleteTitle: "Delete this export?"',
                'deleteBody: "The PDF file will be permanently deleted."',
                'confirmDelete: "Delete"',
                'empty: "No export for this project yet."',
                'requestedAt: "Requested {{date}}"',
            ],
        ];

        foreach ($needles as $locale => $localeNeedles) {
            $contents = file_get_contents(resource_path("js/i18n/{$locale}.ts"));

            foreach ($localeNeedles as $needle) {
                $this->assertStringContainsString(
                    $needle,
                    $contents,
                    "The export text {$needle} is missing from {$locale}.ts.",
                );
            }
        }
    }
}
