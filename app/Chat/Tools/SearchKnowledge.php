<?php

namespace App\Chat\Tools;

use App\Actions\Knowledge\SearchKnowledge as SearchKnowledgeAction;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Validation\Rule;

/**
 * Search over the knowledge pages of the workspace the turn runs in. The
 * scope follows the requesting user exactly as the screens show it: a
 * guest's roster, a member's perimeter, transverse pages for full members
 * only. The action never fails: when the embeddings provider cannot serve
 * the semantic ranking, the tool answers the keyword fallback instead,
 * labelled with the search mode and the cause — the turn never breaks.
 */
class SearchKnowledge extends ChatTool
{
    public function name(): string
    {
        return 'search_knowledge';
    }

    public function description(): string
    {
        return 'Search over the knowledge pages of a workspace. A natural-language question is answered by semantic similarity ranking (mode "semantic"). When the embeddings provider is unavailable or misconfigured, the same query is answered by a keyword fallback over title and body (mode "lexical") with a reason naming the cause: embeddings_not_configured, embeddings_unreachable, embedding_dimension_mismatch or no_vectorized_pages. Use it to locate relevant pages before get_knowledge.';
    }

    public function schema(): array
    {
        return [
            'query' => [
                'type' => 'string',
                'description' => 'Natural-language question to search for',
                'required' => true,
            ],
            'project_id' => [
                'type' => 'string',
                'description' => 'Restrict results to pages attached to this project ULID',
            ],
            'limit' => [
                'type' => 'integer',
                'description' => 'Max results (1-50, default 10)',
            ],
        ];
    }

    protected function rules(Workspace $workspace): array
    {
        return [
            'query' => ['required', 'string', 'max:500'],
            'project_id' => [
                'nullable', 'ulid',
                Rule::exists('projects', 'id')->where('workspace_id', $workspace->id),
            ],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    protected function execute(array $validated, Workspace $workspace, User $user): array
    {
        $search = (new SearchKnowledgeAction)->search(
            $workspace,
            $validated['query'],
            $validated['project_id'] ?? null,
            $validated['limit'] ?? 10,
            $user,
        );

        return [
            'mode' => $search['mode'],
            'reason' => $search['reason'],
            'results' => $search['results'],
        ];
    }
}
