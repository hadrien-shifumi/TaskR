<?php

namespace App\Actions\Knowledge;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Models\Project;
use App\Models\User;
use App\Support\KnowledgeExportDocument;
use App\Support\KnowledgeExportPages;
use App\Support\WorkspaceContext;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use Symfony\Component\HttpFoundation\Response;

class ExportKnowledgePages
{
    use AsController;
    use AuthorizesWorkspaceAccess;

    /**
     * Download the knowledge base of one project as a PDF document: a
     * cover, the glossary page as an introduction when the project has
     * one, a numbered summary, then one section per page in the order of
     * the tree.
     *
     * The perimeter is the one of the knowledge scope filter: the pages
     * attached to the project, the trash, the transverse pages and the
     * other projects left out. A project out of reach fails exactly like a
     * nonexistent one — never confirming it exists; a project without a
     * page is refused with a message — the export never hands over an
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
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'project' => ['required', 'string', 'ulid'],
        ];
    }

    public function asController(ActionRequest $request, KnowledgeExportDocument $document): Response
    {
        $context = app(WorkspaceContext::class);
        $workspace = $context->getOrFail();

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $projectId = $request->validated('project');

        // The workspace scope hides the projects of the other workspaces,
        // the perimeter guard the ones the user does not belong to: both
        // answer like an unknown project.
        $project = Project::query()->findOrFail(is_string($projectId) ? $projectId : '');
        $context->abortUnlessProjectAccessible($user, $project);

        $pages = KnowledgeExportPages::of($project);

        if ($pages === []) {
            throw ValidationException::withMessages([
                'project' => [__('validation.knowledge.export_empty')],
            ]);
        }

        return $this->pdfDownload(
            $document->pdf($workspace->name, $project->name, $pages),
            $this->filename($project),
        );
    }

    /**
     * PDF download: the document as an attachment.
     *
     * Named `pdfDownload`, never `pdfResponse` or `jsonResponse`: those
     * collide with the controller decorator's response hooks — a private
     * `jsonResponse` is still seen by `method_exists` and breaks any
     * JSON-expecting client with an accessibility TypeError.
     */
    private function pdfDownload(string $pdf, string $filename): Response
    {
        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, $filename, ['Content-Type' => 'application/pdf']);
    }

    /**
     * Dated file name carrying the project: repeated exports stay
     * distinguishable in the downloads folder. A name with nothing
     * slugifiable falls back on the end of the identifier, so two such
     * projects never share a file name.
     */
    private function filename(Project $project): string
    {
        $slug = Str::slug($project->name);
        $slug = $slug !== '' ? $slug : 'projet-'.Str::lower(Str::substr($project->getKey(), -6));

        return 'base-connaissance-'.$slug.'-'.now()->format('Y-m-d').'.pdf';
    }
}
