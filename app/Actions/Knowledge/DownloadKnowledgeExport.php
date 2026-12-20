<?php

namespace App\Actions\Knowledge;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The download of a stored knowledge export: the merged PDF is streamed
 * from the private disk as a dated attachment — it is never exposed
 * through a public URL. Only a ready export answers: anything else (the
 * request is still running, the rendering failed, the file vanished)
 * refuses exactly like an unknown resource.
 */
class DownloadKnowledgeExport
{
    use AsController;
    use AuthorizesWorkspaceAccess;

    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    public function asController(ActionRequest $request, KnowledgeExport $export): StreamedResponse
    {
        $context = app(WorkspaceContext::class);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        // The workspace scope hides the exports of the other workspaces,
        // the perimeter guard the projects the user does not belong to:
        // both answer like an unknown export.
        $context->abortUnlessProjectAccessible($user, $export->project);

        if ($export->status !== KnowledgeExportStatus::Ready) {
            abort(404);
        }

        $disk = Storage::disk('local');

        if (! $disk->exists((string) $export->file_path)) {
            // The file vanished despite the ready status: the export is
            // marked failed for its requester — flipped from the ready
            // state only — and the download refuses like an unknown
            // resource.
            KnowledgeExport::query()
                ->whereKey($export->getKey())
                ->where('status', KnowledgeExportStatus::Ready)
                ->update([
                    'status' => KnowledgeExportStatus::Failed->value,
                    'error' => "Impossible de retrouver le fichier de l'export {$export->getKey()} sur le disque privé.",
                ]);

            abort(404);
        }

        return $disk->download((string) $export->file_path, $this->filename($export), ['Content-Type' => 'application/pdf']);
    }

    /**
     * Dated file name carrying the project: repeated exports stay
     * distinguishable in the downloads folder. A name with nothing
     * slugifiable falls back on the end of the identifier, so two such
     * projects never share a file name. The date is the export's request
     * date, not the download's — one export means one frozen document.
     *
     * Named `filename`, never `pdfResponse` or `jsonResponse`: those
     * collide with the controller decorator's response hooks.
     */
    private function filename(KnowledgeExport $export): string
    {
        $slug = Str::slug($export->project->name);
        $slug = $slug !== '' ? $slug : 'projet-'.Str::lower(Str::substr($export->project->getKey(), -6));

        return 'base-connaissance-'.$slug.'-'.$export->created_at->format('Y-m-d').'.pdf';
    }
}
