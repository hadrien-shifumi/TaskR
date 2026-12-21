<?php

use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Enums\KnowledgeExportStatus;
use App\Jobs\RenderKnowledgeExportSection;
use App\Models\KnowledgeExport;
use App\Models\KnowledgePage;
use App\Models\Membership;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Pest\Browser\Api\PendingAwaitablePage;
use PHPUnit\Framework\Assert;

const EXPORT_ISSUE_ROWS = '[data-test^="issue-row-"]';

/**
 * Polyfill the in-page download machinery. The export flows hand the file
 * to the browser through `URL.createObjectURL` + a programmatic click on
 * an anchor carrying `download` — neither is capturable by the plugin, so
 * both are wrapped: the blob is kept on `window.__exportBlob` and the
 * file name on `window.__exportDownload`. The real download is swallowed
 * (the anchor click never leaves the page), everything before it — the
 * request, the response, the name, the content — stays observable.
 */
function captureBrowserDownload(PendingAwaitablePage $page): void
{
    $page->script(<<<'JS'
        window.__exportBlob = null;
        window.__exportDownload = null;

        const createObjectURL = URL.createObjectURL.bind(URL);

        URL.createObjectURL = (blob) => {
            window.__exportBlob = blob;

            return createObjectURL(blob);
        };

        const anchorClick = HTMLAnchorElement.prototype.click;

        HTMLAnchorElement.prototype.click = function () {
            if (this.hasAttribute('download')) {
                window.__exportDownload = this.download;

                return;
            }

            return anchorClick.call(this);
        };

        // A trailing non-function statement: the evaluator calls the value
        // of the last expression when it is a function — which would invoke
        // the override above with no receiver and throw.
        window.__exportCaptureInstalled = true;
        JS);
}

/** Forget the previous capture so the next export is proven on its own. */
function resetCapturedDownload(PendingAwaitablePage $page): void
{
    $page->script('window.__exportBlob = null; window.__exportDownload = null');
}

/**
 * Wait (bounded) for the captured export blob and return its leading bytes
 * and its decoded text. The UTF-8 BOM is proven at the byte level — text
 * decoding consumes it, so it is invisible in the decoded text.
 *
 * @return array{magic: string, text: string}
 */
function capturedDownload(PendingAwaitablePage $page): array
{
    $capture = $page->script(<<<'JS'
        async () => {
            const deadline = Date.now() + 10000;

            while (window.__exportBlob === null && Date.now() < deadline) {
                await new Promise((resolve) => setTimeout(resolve, 50));
            }

            if (window.__exportBlob === null) {
                return null;
            }

            const buffer = await window.__exportBlob.arrayBuffer();
            const bytes = new Uint8Array(buffer);

            let magic = '';

            for (let i = 0; i < 3 && i < bytes.length; i++) {
                magic += String.fromCharCode(bytes[i]);
            }

            return { magic, text: new TextDecoder().decode(bytes) };
        }
        JS);

    if (! is_array($capture)) {
        Assert::fail('The export did not hand a file to the browser within 10 seconds.');
    }

    return ['magic' => (string) $capture['magic'], 'text' => (string) $capture['text']];
}

/** The file name the export flow gave to the download, if any. */
function capturedDownloadName(PendingAwaitablePage $page): ?string
{
    $name = $page->script('window.__exportDownload');

    return is_string($name) ? $name : null;
}

/**
 * The titles of the issue rows currently on screen, in display order.
 *
 * @return list<string>
 */
function visibleIssueTitles(PendingAwaitablePage $page): array
{
    return $page->script(<<<'JS'
        () => Array.from(document.querySelectorAll('[data-test^="issue-row-"]'))
            .map((row) => row.querySelector('[data-test^="issue-title-"]').textContent.trim())
        JS);
}

it('exports the filtered issues as CSV and JSON with a counter that follows the filter', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/issues');

    // The export counter starts at the unfiltered total (10 seeded issues).
    $page->assertSeeIn('@issues-export', 'Export (10)');
    $page->assertCount(EXPORT_ISSUE_ROWS, 10);

    // Narrow the list through the UI: the counter follows the filter.
    $page->click('@filter-select-category')
        ->click('[role="option"]:has-text("Done")');
    $page->assertQueryStringHas('category', 'done');
    $page->assertCount(EXPORT_ISSUE_ROWS, 4);
    $page->assertSeeIn('@issues-export', 'Export (4)');

    // CSV export: dated file name, UTF-8 BOM, French headers, and exactly
    // the tickets on screen — the filters travelled to the file.
    captureBrowserDownload($page);
    $page->click('@issues-export')
        ->click('@issues-export-csv');

    $csv = capturedDownload($page);

    $lines = array_values(array_filter(
        array_map('trim', explode("\n", $csv['text'])),
        fn (string $line) => $line !== '',
    ));

    expect($csv['magic'])->toBe("\u{00EF}\u{00BB}\u{00BF}")
        ->and(array_slice(str_getcsv($lines[0]), 0, 4))->toBe(['Identifiant', 'Titre', 'Projet', 'Statut'])
        ->and($lines)->toHaveCount(5); // header + the 4 visible rows

    $csvTitles = array_map(
        fn (string $line) => str_getcsv($line)[1],
        array_slice($lines, 1),
    );

    expect($csvTitles)->toEqualCanonicalizing(visibleIssueTitles($page));
    expect(capturedDownloadName($page))->toBe('tickets-'.now()->format('Y-m-d').'.csv');

    // JSON export of the same filtered view: a bare array that decodes.
    resetCapturedDownload($page);
    $page->click('@issues-export')
        ->click('@issues-export-json');

    $rows = json_decode(capturedDownload($page)['text'], true);

    expect($rows)->toBeArray()->toHaveCount(4)
        ->and(array_column($rows, 'title'))->toEqualCanonicalizing(visibleIssueTitles($page))
        ->and($rows[0]['project'])->toBe('Refonte site vitrine');
    expect(capturedDownloadName($page))->toBe('tickets-'.now()->format('Y-m-d').'.json');

    $page->assertNoSmoke();
});

it('refuses the issues export beyond the volume limit with the server message', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    seedProjectWithHealth($workspace, $owner);
    config(['taskr.export_max_rows' => 2]);
    $this->actingAs($owner);

    $page = visit('/issues');

    // 10 seeded issues against a limit lowered to 2 for the scenario:
    // the export is refused, the localized message shows and no file is
    // handed to the browser.
    captureBrowserDownload($page);
    $page->click('@issues-export')
        ->click('@issues-export-csv');

    $page->assertSeeIn('@export-error', 'The export is limited to 2 tickets. Narrow the filters to reduce the volume.');
    expect(capturedDownloadName($page))->toBeNull();

    $page->assertNoSmoke();
});

it('exports the time entries of the chosen period from the project health page', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // The export dialog opens with format and a bounded period.
    $page->click('@time-export');
    $page->assertVisible('@time-export-format');

    $today = now()->toDateString();

    // A period covering the three seeded entries (all worked today).
    $page->fill('@time-export-after', now()->startOfMonth()->toDateString())
        ->fill('@time-export-before', $today);

    captureBrowserDownload($page);
    $page->click('@time-export-submit');

    $csv = capturedDownload($page);

    $lines = array_values(array_filter(
        array_map('trim', explode("\n", $csv['text'])),
        fn (string $line) => $line !== '',
    ));

    // Dated file name, French headers, the three entries of the period.
    expect($csv['magic'])->toBe("\u{00EF}\u{00BB}\u{00BF}")
        ->and(array_slice(str_getcsv($lines[0]), 0, 5))->toBe(['Identifiant', 'Ticket', 'Titre du ticket', 'Projet', 'Auteur'])
        ->and($lines)->toHaveCount(4); // header + the 3 entries

    $entries = array_slice($lines, 1);

    foreach ($entries as $entry) {
        expect(str_getcsv($entry)[5])->toBe($today); // Date du travail
    }

    expect(array_map(fn (string $entry) => str_getcsv($entry)[2], $entries))
        ->toEqualCanonicalizing(['B1', 'IP2', 'D1']);
    expect($csv['text'])->toContain(',100.00,')->toContain(',4.00,');
    expect(capturedDownloadName($page))->toBe('saisies-temps-'.now()->format('Y-m-d').'.csv');

    // A period that covers no entry exports the header only: the chosen
    // window truly bounds the export.
    resetCapturedDownload($page);
    $page->click('@time-export')
        ->fill('@time-export-after', now()->addDay()->toDateString())
        ->fill('@time-export-before', now()->addDays(2)->toDateString())
        ->click('@time-export-submit');

    $empty = capturedDownload($page);

    $emptyLines = array_values(array_filter(
        array_map('trim', explode("\n", $empty['text'])),
        fn (string $line) => $line !== '',
    ));

    expect($emptyLines)->toHaveCount(1); // header only
    expect(capturedDownloadName($page))->toBe('saisies-temps-'.now()->format('Y-m-d').'.csv');

    $page->assertNoSmoke();
});

it('refuses the time export beyond the volume limit with the server message', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    config(['taskr.export_max_rows' => 2]);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // Three seeded entries against a limit lowered to 2 for the scenario.
    $page->click('@time-export');

    captureBrowserDownload($page);
    $page->click('@time-export-submit');

    $page->assertSeeIn('@export-error', 'The export is limited to 2 time entries. Narrow the filters to reduce the volume.');
    expect(capturedDownloadName($page))->toBeNull();

    // The dialog stays open, inviting the user to narrow the period.
    $page->assertVisible('@time-export-format');

    $page->assertNoSmoke();
});

it('hands the owner the complete workspace backup as a zip archive', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/');

    // The backup route answers an attachment: navigating to it would be a
    // download the plugin cannot observe, so it is fetched in-page and
    // inspected from the response itself.
    $backup = $page->script(<<<'JS'
        async () => {
            const response = await fetch('/backup');
            const buffer = await response.arrayBuffer();
            const bytes = new Uint8Array(buffer);

            return {
                status: response.status,
                type: response.headers.get('content-type'),
                disposition: response.headers.get('content-disposition'),
                size: buffer.byteLength,
                magic: String.fromCharCode(bytes[0], bytes[1]),
            };
        }
        JS);

    expect($backup['status'])->toBe(200)
        ->and($backup['type'])->toBe('application/zip')
        ->and($backup['magic'])->toBe('PK')
        ->and($backup['size'])->toBeGreaterThan(1000)
        ->and($backup['disposition'])->toContain('sauvegarde-ws-'.now()->format('Y-m-d').'.zip');

    $page->assertNoSmoke();
});

it('refuses the workspace backup to a non-owner', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $member = User::factory()->create();
    Membership::create(['user_id' => $member->id, 'workspace_id' => $workspace->id, 'role' => 'member']);
    $this->actingAs($member);

    // The member browses the workspace normally — the refusal targets the
    // backup, not the session.
    $page = visit('/');
    $page->assertSee('WS');

    $status = $page->script(<<<'JS'
        async () => {
            const response = await fetch('/backup');
            await response.arrayBuffer();

            return response.status;
        }
        JS);

    expect($status)->toBe(403);

    $page->assertNoSmoke();
});

/**
 * Browser fixture for the knowledge PDF export: a first project with a
 * root page, its child and a glossary page, a second project with one
 * page, and a transverse page.
 *
 * @return array{0: Project, 1: Project}
 */
function seedKnowledgeBaseForExport(User $owner, Workspace $workspace): array
{
    // Knowledge pages vectorize asynchronously: the job never runs here.
    Queue::fake();
    app(WorkspaceContext::class)->set($workspace);

    $alpha = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);
    $beta = CreateProject::run($workspace, $owner, ['name' => 'Beta']);

    $root = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Racine Alpha', 'body' => 'Le corps de la racine.', 'project_id' => $alpha->id,
    ]);
    CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Enfant Alpha', 'body' => 'Le corps de l\'enfant.', 'project_id' => $alpha->id, 'parent_id' => $root->id,
    ]);
    CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Glossaire Alpha', 'body' => 'Le vocabulaire d\'Alpha.', 'project_id' => $alpha->id,
    ]);
    CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Page Beta', 'body' => 'Le corps de Beta.', 'project_id' => $beta->id,
    ]);
    CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Page transverse', 'body' => 'Le corps transverse.',
    ]);

    return [$alpha, $beta];
}

it('offers the PDF export of the knowledge base for a project scope only', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    [$alpha] = seedKnowledgeBaseForExport($owner, $workspace);
    $this->actingAs($owner);

    // No scope chosen yet: the action is not offered.
    $page = visit('/knowledge');
    $page->assertMissing('@knowledge-export-pdf');

    // The transverse scope has no document of its own.
    $page->click('@filter-select-project');
    $page->click('[role="option"]:has-text("Cross-workspace only")');
    $page->assertQueryStringHas('project', 'transverse');
    $page->assertMissing('@knowledge-export-pdf');

    // A project scope: the action appears, in the page actions.
    $page->click('@filter-select-project');
    $page->click('[role="option"]:has-text("Alpha")');
    $page->assertQueryStringHas('project', $alpha->id);
    $page->assertVisible('@knowledge-export-pdf');
    $page->assertSeeIn('@knowledge-export-pdf', 'Export as PDF');

    // On a phone the page actions wrap under the title: still reachable,
    // with no page open.
    $mobile = visit('/knowledge?project='.$alpha->id)->on()->mobile();
    $mobile->assertVisible('@knowledge-export-pdf')
        ->assertNoSmoke();
});

it('records the export request of the scoped project instead of downloading a file', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    [$alpha] = seedKnowledgeBaseForExport($owner, $workspace);
    $this->actingAs($owner);

    $page = visit('/knowledge?project='.$alpha->id);

    captureBrowserDownload($page);
    $page->click('@knowledge-export-pdf');

    // The button opens the cherry-pick dialog: it opens on the whole
    // project, and the submit records the request.
    $page->assertSeeIn('@knowledge-export-count', '3 / 3 pages');
    $page->click('@knowledge-export-submit');

    // No file comes back: the confirmation flash replaces the download,
    // the rendering runs in the background.
    $page->assertSeeIn('@flash-banner', 'PDF export requested: it will be available shortly in the exports list.');
    expect(capturedDownloadName($page))->toBeNull();

    // The request is recorded, pending, with the frozen snapshot of the
    // project's pages — one render job per page was queued.
    $export = KnowledgeExport::query()->where('project_id', $alpha->id)->sole();

    expect($export->workspace_id)->toBe($workspace->id)
        ->and($export->requested_by)->toBe($owner->id)
        ->and($export->status)->toBe(KnowledgeExportStatus::Pending)
        ->and($export->sections_total)->toBe(3)
        ->and($export->page_ids)->toHaveCount(3);
    Queue::assertPushed(RenderKnowledgeExportSection::class, 3);

    $page->assertNoSmoke();
});

it('cherry-picks the pages of the knowledge PDF export', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    [$alpha] = seedKnowledgeBaseForExport($owner, $workspace);
    $this->actingAs($owner);

    $pageId = fn (string $title): string => (string) KnowledgePage::query()
        ->where('project_id', $alpha->id)
        ->where('title', $title)
        ->value('id');

    $racine = $pageId('Racine Alpha');
    $enfant = $pageId('Enfant Alpha');
    $glossaire = $pageId('Glossaire Alpha');

    $page = visit('/knowledge?project='.$alpha->id);

    // The dialog opens on the whole project: every page checked.
    $page->click('@knowledge-export-pdf');
    $page->assertSeeIn('@knowledge-export-count', '3 / 3 pages');

    // Disconnecting a sub-page leaves its parent checked.
    $page->click('[data-test="knowledge-export-page-'.$enfant.'"]');
    $page->assertSeeIn('@knowledge-export-count', '2 / 3 pages');

    // Unchecking the parent drops its whole subtree — a sub-page never
    // ships without its parent. The click unchecks (the parent was still
    // checked) and the count drops to the only remaining page.
    $page->click('[data-test="knowledge-export-page-'.$racine.'"]');
    $page->assertSeeIn('@knowledge-export-count', '1 / 3 pages');

    // Checking the orphaned child completes its ancestor chain: the
    // parent rides along — a count of 2 would mean the chain was not
    // completed.
    $page->click('[data-test="knowledge-export-page-'.$enfant.'"]');
    $page->assertSeeIn('@knowledge-export-count', '3 / 3 pages');

    // Unchecking the parent again drops the subtree with it.
    $page->click('[data-test="knowledge-export-page-'.$racine.'"]');
    $page->assertSeeIn('@knowledge-export-count', '1 / 3 pages');

    // Selecting the parent ships its whole subtree by default.
    $page->click('[data-test="knowledge-export-page-'.$racine.'"]');
    $page->assertSeeIn('@knowledge-export-count', '3 / 3 pages');

    // The cherry-pick itself: the child is disconnected from the parent.
    $page->click('[data-test="knowledge-export-page-'.$enfant.'"]');
    $page->assertSeeIn('@knowledge-export-count', '2 / 3 pages');

    $page->click('@knowledge-export-submit');

    // The snapshot freezes the selection in the document order: the
    // disconnected child is left out, the roots read alphabetically.
    $export = KnowledgeExport::query()->where('project_id', $alpha->id)->sole();

    expect($export->sections_total)->toBe(2)
        ->and($export->page_ids)->toBe([$glossaire, $racine]);

    $page->assertNoSmoke();
});

it('refuses the knowledge PDF export of a project without pages at the selection step', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    app(WorkspaceContext::class)->set($workspace);

    // A project without any knowledge page: the action is offered (the
    // scope exists), but the dialog opens on an empty tree — nothing to
    // select, the request never leaves the client. The server keeps its
    // own refusal for a crafted request.
    $empty = CreateProject::run($workspace, $owner, ['name' => 'Vide']);
    $this->actingAs($owner);

    $page = visit('/knowledge?project='.$empty->id);

    $page->click('@knowledge-export-pdf');
    $page->assertSeeIn('@knowledge-export-dialog', 'This project holds no knowledge page yet.');
    $page->assertSeeIn('@knowledge-export-count', '0 / 0 pages');

    expect(KnowledgeExport::count())->toBe(0);

    $page->assertNoSmoke();
});

it('follows a knowledge export from the request to the download and the deletion', function () {
    [$owner, $workspace] = setupBrowserWorkspace();

    // Seed like the fixture below does — pages vectorize asynchronously
    // and no embeddings provider exists in tests — then restore the real
    // queue: the export jobs must run synchronously for the stored PDF
    // to be ready when the redirect lands.
    $queue = app('queue');
    Queue::fake();
    app(WorkspaceContext::class)->set($workspace);
    $alpha = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);
    $root = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Racine Alpha', 'body' => 'Le corps de la racine.', 'project_id' => $alpha->id,
    ]);
    CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Glossaire Alpha', 'body' => 'Le vocabulaire d\'Alpha.', 'project_id' => $alpha->id,
    ]);
    app()->instance('queue', $queue);

    $this->actingAs($owner);

    $page = visit('/knowledge?project='.$alpha->id);

    // The panel exists on a project scope, and lists nothing yet.
    $page->assertVisible('@knowledge-exports-panel');
    $page->assertSeeIn('@knowledge-exports-panel', 'No export for this project yet.');

    // The request is recorded through the cherry-pick dialog, which opens
    // on the whole project; the synchronous queue stores the PDF
    // before the redirect lands — the panel already shows it ready.
    $page->click('@knowledge-export-pdf');
    $page->click('@knowledge-export-submit');
    $page->assertSeeIn('@flash-banner', 'PDF export requested: it will be available shortly in the exports list.');
    $page->waitForText('Ready');
    $page->assertSeeIn('@knowledge-export-row', 'Ready');

    // The stored PDF reaches the browser through the captured blob
    // helper, named after the project.
    captureBrowserDownload($page);
    $page->click('@knowledge-export-download');
    $download = capturedDownload($page);

    expect($download['text'])->toStartWith('%PDF-')
        ->and(capturedDownloadName($page))->toStartWith('base-connaissance-alpha-');

    // The deletion asks for confirmation, then the row is gone.
    $page->click('@knowledge-export-delete');
    $page->waitForText('Delete this export?');
    $page->click('@confirm-delete-export');
    $page->assertSeeIn('@flash-banner', 'PDF export deleted.');
    $page->waitForText('No export for this project yet.');
    $page->assertMissing('@knowledge-export-row');

    $page->assertNoSmoke();
});
