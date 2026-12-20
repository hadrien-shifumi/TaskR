<?php

namespace App\Actions\Knowledge;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Models\KnowledgeExport;
use App\Models\User;
use App\Responders\Knowledge\KnowledgeRedirectResponder;
use App\Support\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;

/**
 * The deletion of a knowledge export, at any status: the stored file,
 * the scratch chunks a running export may still hold, and the record
 * itself go away together. The jobs still in flight ignore a missing
 * export silently — no orphan artifact, no error.
 */
class DeleteKnowledgeExport
{
    use AsController;
    use AuthorizesWorkspaceAccess;

    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    public function asController(ActionRequest $request, KnowledgeExport $export, KnowledgeRedirectResponder $responder): RedirectResponse
    {
        $context = app(WorkspaceContext::class);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        // The workspace scope hides the exports of the other workspaces,
        // the perimeter guard the projects the user does not belong to:
        // both answer like an unknown export.
        $context->abortUnlessProjectAccessible($user, $export->project);

        $this->handle($export);

        return $responder->exportDeleted($export);
    }

    public function handle(KnowledgeExport $export): void
    {
        // `Storage::delete` stays silent on a missing path: an export
        // without a stored file (still running, already failed) deletes
        // the same way.
        if ($export->file_path !== null) {
            Storage::disk('local')->delete($export->file_path);
        }

        Storage::disk('tmp')->deleteDirectory('knowledge-exports/'.$export->getKey());

        $export->delete();
    }
}
