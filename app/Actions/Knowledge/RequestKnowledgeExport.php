<?php

namespace App\Actions\Knowledge;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Enums\KnowledgeExportStatus;
use App\Jobs\RenderKnowledgeExportSection;
use App\Models\KnowledgeExport;
use App\Models\Project;
use App\Models\User;
use App\Responders\Knowledge\KnowledgeRedirectResponder;
use App\Support\KnowledgeExportPages;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;

class RequestKnowledgeExport
{
    use AsController;
    use AuthorizesWorkspaceAccess;

    /**
     * Serializes the request window of one project: two simultaneous
     * requests must not both decide no export is active. One lock per
     * project, so projects never block each other.
     */
    public const DEDUP_LOCK_PREFIX = 'knowledge-export:';

    private const DEDUP_LOCK_SECONDS = 15;

    /**
     * Records the PDF export request of one project: the pages are frozen
     * in a snapshot, the rendering is queued, the file itself arrives
     * later — nothing is built inside the request.
     *
     * The perimeter is the one of the knowledge scope filter: the pages
     * attached to the project, the trash, the transverse pages and the
     * other projects left out. A project out of reach fails exactly like a
     * nonexistent one — never confirming it exists; a project without a
     * page is refused with a message — the export never starts from an
     * empty document.
     */
    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    /**
     * The project scope is mandatory, and must be a project id: the
     * transverse scope has no document of its own. Its existence is not
     * checked here — it is resolved below, under the same answer for an
     * unknown id and an out-of-reach one.
     *
     * The optional `pages` list cherry-picks the snapshot: a list of page
     * ids of the project, empty refused, every id re-checked against the
     * project's living pages below — the shape rules only pin the wire
     * format. Omitted, the export ships the whole project.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'project' => ['required', 'string', 'ulid'],
            'pages' => ['nullable', 'array'],
            'pages.*' => ['string', 'ulid'],
        ];
    }

    /**
     * The recorded request, or null when an export is already active for
     * the project — the caller answers "already running" instead of
     * duplicating the work.
     *
     * `$pageIds` null ships the whole project; a list cherry-picks it —
     * validated against the project's pages (unknown ids, a sub-page
     * without its parent) before the snapshot is frozen.
     *
     * @param  list<mixed>|null  $pageIds
     */
    public function handle(User $user, Project $project, ?array $pageIds = null): ?KnowledgeExport
    {
        $lock = $this->acquireDedupLock($project);

        // The lock is held elsewhere: an export is being recorded right
        // now, the same "already running" answer applies.
        if ($lock === false) {
            return null;
        }

        try {
            $active = KnowledgeExport::query()
                ->where('project_id', $project->getKey())
                ->whereIn('status', [KnowledgeExportStatus::Pending, KnowledgeExportStatus::Rendering])
                ->exists();

            if ($active) {
                return null;
            }

            $pages = KnowledgeExportPages::of($project);

            $snapshot = $pageIds === null ? $pages : $this->selectedPages($pages, $pageIds);

            if ($snapshot === []) {
                throw ValidationException::withMessages([
                    'project' => [__('validation.knowledge.export_empty')],
                ]);
            }

            $pageIds = array_map(fn (array $page): string => $page['id'], $snapshot);

            $export = DB::transaction(function () use ($user, $project, $pageIds): KnowledgeExport {
                return KnowledgeExport::create([
                    'workspace_id' => $project->workspace_id,
                    'project_id' => $project->getKey(),
                    'requested_by' => $user->id,
                    'status' => KnowledgeExportStatus::Pending,
                    'page_ids' => $pageIds,
                    'sections_total' => count($pageIds),
                    'sections_done' => 0,
                ]);
            });

            // Dispatched after the transaction: a job running inside it
            // would start before the row is committed and find nothing.
            foreach (array_keys($pageIds) as $index) {
                RenderKnowledgeExportSection::dispatch($export->id, $index);
            }

            return $export;
        } finally {
            $lock?->release();
        }
    }

    public function asController(ActionRequest $request, KnowledgeRedirectResponder $responder): RedirectResponse
    {
        $context = app(WorkspaceContext::class);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $projectId = $request->validated('project');

        // The workspace scope hides the projects of the other workspaces,
        // the perimeter guard the ones the user does not belong to: both
        // answer like an unknown project.
        $project = Project::query()->findOrFail(is_string($projectId) ? $projectId : '');
        $context->abortUnlessProjectAccessible($user, $project);

        // The cherry-pick rides the body when the dialog sends one: the
        // shape rules already pinned it to a list of ULID strings, null
        // keeps the whole project.
        $pages = $request->validated('pages');

        $export = $this->handle($user, $project, is_array($pages) ? $pages : null);

        return $export === null
            ? $responder->exportAlreadyRunning($project)
            : $responder->exportRequested($project);
    }

    /**
     * The selection narrowed to the project's pages, in the document
     * order the full export reads them — the request order never leaks
     * into the snapshot.
     *
     * Three refusals, all on the `pages` field: an empty selection (the
     * export never starts from an empty document), an id that matches no
     * living page of the project (trashed, another project's, another
     * workspace's — the same answer for all), and a sub-page picked
     * without its parent chain: a page never ships without the pages
     * above it, the way the document reads them.
     *
     * @param  list<array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>  $pages
     * @param  list<string>  $requestedIds
     * @return list<array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>
     */
    private function selectedPages(array $pages, array $requestedIds): array
    {
        $requested = array_values(array_unique($requestedIds));

        if ($requested === []) {
            throw ValidationException::withMessages([
                'pages' => [__('validation.knowledge.export_pages_empty')],
            ]);
        }

        $byId = collect($pages)->keyBy('id');

        if (array_diff($requested, $byId->keys()->all()) !== []) {
            throw ValidationException::withMessages([
                'pages' => [__('validation.knowledge.export_pages_unknown')],
            ]);
        }

        $selected = array_flip($requested);

        foreach ($requested as $id) {
            /** @var array{ancestorIds: list<string>} $entry */
            $entry = $byId->get($id);

            foreach ($entry['ancestorIds'] as $ancestorId) {
                if (! isset($selected[$ancestorId])) {
                    throw ValidationException::withMessages([
                        'pages' => [__('validation.knowledge.export_pages_parent')],
                    ]);
                }
            }
        }

        return array_values(array_filter(
            $pages,
            fn (array $page): bool => isset($selected[$page['id']]),
        ));
    }

    /**
     * Takes the deduplication lock for the duration of the critical
     * section. A cache store without lock support (file) skips it — the
     * window then only relies on the active-export lookup, an accepted
     * degradation for such single-server setups.
     *
     * @return Lock|null The held lock, null when the store cannot lock
     *                   (base check only), false when the lock is held
     *                   elsewhere (an export is being recorded).
     */
    private function acquireDedupLock(Project $project): Lock|false|null
    {
        if (! Cache::store()->getStore() instanceof LockProvider) {
            return null;
        }

        $lock = Cache::lock(self::DEDUP_LOCK_PREFIX.$project->getKey(), self::DEDUP_LOCK_SECONDS);

        return $lock->get() ? $lock : false;
    }
}
