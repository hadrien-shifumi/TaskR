<?php

namespace App\Actions\Knowledge;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;

class SearchKnowledgeReferences
{
    use AsController;
    use AsObject;
    use AuthorizesWorkspaceAccess;

    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Empty query = the most recently updated pages.
            'q' => ['nullable', 'string', 'max:500'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:25'],
        ];
    }

    /**
     * The knowledge pages of the workspace within the reader's perimeter —
     * the fast title search behind the `_` autocompletion, never the
     * semantic engine. Transverse pages ride along for full members only,
     * a guest sees their teams' pages, and the trash stays excluded
     * through the model's soft-delete scope. Each row carries the project
     * name and the ancestor path as plain titles (root first) for the
     * autocomplete context.
     *
     * @return list<array{id: string, title: string, projectId: string|null, projectName: string|null, path: list<string>}>
     */
    public function handle(Workspace $workspace, string $q = '', int $limit = 10, ?User $user = null): array
    {
        $context = app(WorkspaceContext::class);
        $scope = $user instanceof User ? $context->accessibleProjectIds($user) : null;
        $seesTransverse = ! $user instanceof User || $context->seesTransverseKnowledgePages($user);

        // An out-of-perimeter reader has no page to reach: skip the query.
        if ($scope === [] && ! $seesTransverse) {
            return [];
        }

        $search = trim($q);

        return KnowledgePage::query()
            ->when($scope !== null, fn (Builder $query) => $query->where(function (Builder $query) use ($scope, $seesTransverse): void {
                $query->whereIn('project_id', $scope);

                if ($seesTransverse) {
                    $query->orWhereNull('project_id');
                }
            }))
            ->when($search !== '', fn (Builder $query) => $query->whereRaw(
                "LOWER(title) LIKE ? ESCAPE '\\'",
                ['%'.mb_strtolower($this->escapeLike($search)).'%'],
            ))
            ->orderByDesc('updated_at')
            ->orderBy('title')
            ->with('project:id,name')
            ->limit($limit)
            ->get()
            ->map(fn (KnowledgePage $page): array => [
                'id' => $page->id,
                'title' => $page->title,
                'projectId' => $page->project_id,
                'projectName' => $page->project?->name,
                'path' => array_map(
                    fn (array $ancestor): string => $ancestor['title'],
                    $page->ancestorChain(),
                ),
            ])
            ->values()
            ->all();
    }

    public function asController(ActionRequest $request): JsonResponse
    {
        $workspace = app(WorkspaceContext::class)->getOrFail();

        $data = $request->validated();

        return response()->json($this->handle(
            $workspace,
            (string) ($data['q'] ?? ''),
            (int) ($data['limit'] ?? 10),
            $request->user(),
        ));
    }

    /**
     * Escape the LIKE wildcards so a user-typed `%`, `_` or `\` matches
     * itself.
     */
    private function escapeLike(string $search): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
    }
}
