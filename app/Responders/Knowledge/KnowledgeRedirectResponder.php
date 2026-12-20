<?php

namespace App\Responders\Knowledge;

use App\Models\KnowledgeExport;
use App\Models\KnowledgePage;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;

class KnowledgeRedirectResponder
{
    public function created(KnowledgePage $page): RedirectResponse
    {
        return redirect()
            ->route('knowledge.show', $page)
            ->with('status', __('flash.page.created', ['title' => $page->title]));
    }

    public function updated(KnowledgePage $page): RedirectResponse
    {
        return redirect()
            ->route('knowledge.show', $page)
            ->with('status', __('flash.page.updated', ['title' => $page->title]));
    }

    public function deleted(): RedirectResponse
    {
        return redirect()
            ->route('knowledge.index')
            ->with('status', __('flash.page.deleted'));
    }

    public function restored(KnowledgePage $page): RedirectResponse
    {
        return redirect()
            ->route('knowledge.show', $page)
            ->with('status', __('flash.page.restored', ['title' => $page->title]));
    }

    public function forceDeleted(): RedirectResponse
    {
        return redirect()
            ->route('knowledge.trash')
            ->with('status', __('flash.page.force_deleted'));
    }

    public function versionRestored(KnowledgePage $page): RedirectResponse
    {
        return redirect()
            ->route('knowledge.show', $page)
            ->with('status', __('flash.page.version_restored', ['title' => $page->title]));
    }

    public function moved(KnowledgePage $page): RedirectResponse
    {
        return redirect()
            ->route('knowledge.show', $page)
            ->with('status', __('flash.page.moved', ['title' => $page->title]));
    }

    /**
     * The PDF export request was recorded: back to the knowledge index on
     * the project scope, where the exports panel will show the progress.
     */
    public function exportRequested(Project $project): RedirectResponse
    {
        return redirect()
            ->route('knowledge.index', ['project' => $project->id])
            ->with('status', __('flash.knowledge_export.requested'));
    }

    /**
     * An export is already active for the project: the request was not
     * duplicated — the same redirect carries the "already running" flash.
     */
    public function exportAlreadyRunning(Project $project): RedirectResponse
    {
        return redirect()
            ->route('knowledge.index', ['project' => $project->id])
            ->with('status', __('flash.knowledge_export.already_running'));
    }

    /**
     * The export was deleted — file, chunks and record together: back to
     * the knowledge index on the project scope, where the exports list
     * no longer shows it.
     */
    public function exportDeleted(KnowledgeExport $export): RedirectResponse
    {
        return redirect()
            ->route('knowledge.index', ['project' => $export->project_id])
            ->with('status', __('flash.knowledge_export.deleted'));
    }
}
