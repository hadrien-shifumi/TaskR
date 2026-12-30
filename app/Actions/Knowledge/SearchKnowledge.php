<?php

namespace App\Actions\Knowledge;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Responders\Knowledge\KnowledgePageResponder;
use App\Support\EmbeddingDimensionMismatch;
use App\Support\Embeddings;
use App\Support\EmbeddingsNotConfigured;
use App\Support\SqliteVectorMode;
use App\Support\SqliteVectorSearch;
use App\Support\WorkspaceContext;
use ErrorException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

class SearchKnowledge
{
    use AsController;
    use AsObject;
    use AuthorizesWorkspaceAccess;

    /** The search answered through the embeddings pipeline. */
    public const MODE_SEMANTIC = 'semantic';

    /** The search answered through keyword matching (labelled fallback). */
    public const MODE_LEXICAL = 'lexical';

    public const REASON_NOT_CONFIGURED = 'embeddings_not_configured';

    public const REASON_UNREACHABLE = 'embeddings_unreachable';

    public const REASON_DIMENSION_MISMATCH = 'embedding_dimension_mismatch';

    public const REASON_NO_VECTORIZED_PAGES = 'no_vectorized_pages';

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
            'q' => ['required', 'string', 'max:500'],
            'project_id' => [
                'nullable', 'ulid',
                Rule::exists('projects', 'id')->where('workspace_id', app(WorkspaceContext::class)->id()),
            ],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * Embed the query, then rank the workspace's vectorized pages by cosine
     * similarity. The ranking seam is driver-dependent (pgvector in
     * production, native sqlite-vector when configured, or the legacy PHP
     * cosine fallback) but the contract is identical: ranked results with
     * id, title, excerpt, score and the ancestor path (parentChain) for
     * breadcrumb display.
     *
     * The historical contract is preserved: the ranked result list, throwing
     * `EmbeddingsNotConfigured` when the workspace has no usable provider.
     * Consumers that must never fail call `search()` instead.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws EmbeddingsNotConfigured
     */
    public function handle(Workspace $workspace, string $query, ?string $projectId = null, int $limit = 10, ?User $user = null): array
    {
        [$scope, $seesTransverse] = $this->scopeFor($user);

        $this->assertProjectInScope($scope, $projectId);

        $embeddings = Embeddings::forWorkspace($workspace);

        if (! $embeddings->enabled()) {
            throw new EmbeddingsNotConfigured;
        }

        return $this->semanticResults($embeddings->embed($query), $projectId, $scope, $seesTransverse, $limit);
    }

    /**
     * The never-failing variant of the search: whenever the semantic
     * pipeline cannot run — no provider configured, provider unreachable or
     * answering garbage, inconsistent vector dimension, or no vectorized
     * page in the perimeter — the same query is answered by the lexical
     * fallback over the exact same access filters, and the answer is
     * labelled with the search mode and the cause of the fallback. Only the
     * business guards (validation, out-of-perimeter project) still throw.
     *
     * @return array{mode: string, reason: ?string, results: array<int, array<string, mixed>>}
     */
    public function search(Workspace $workspace, string $query, ?string $projectId = null, int $limit = 10, ?User $user = null): array
    {
        [$scope, $seesTransverse] = $this->scopeFor($user);

        $this->assertProjectInScope($scope, $projectId);

        $embeddings = Embeddings::forWorkspace($workspace);

        if (! $embeddings->enabled()) {
            return $this->lexicalResults($query, $projectId, $scope, $seesTransverse, $limit, self::REASON_NOT_CONFIGURED);
        }

        // The narrow guard: only the embedding call's own failures fall
        // back. Everything else (SQL errors, bugs) must stay visible.
        try {
            $vector = $embeddings->embed($query);
        } catch (ConnectionException|RequestException) {
            return $this->lexicalResults($query, $projectId, $scope, $seesTransverse, $limit, self::REASON_UNREACHABLE);
        } catch (EmbeddingDimensionMismatch) {
            return $this->lexicalResults($query, $projectId, $scope, $seesTransverse, $limit, self::REASON_DIMENSION_MISMATCH);
        } catch (ErrorException) {
            // A provider answer without the expected data/embedding shape.
            return $this->lexicalResults($query, $projectId, $scope, $seesTransverse, $limit, self::REASON_UNREACHABLE);
        }

        $hasVectorizedPages = $this->vectorizedPages($projectId, $scope, $seesTransverse)
            ->exists();

        if (! $hasVectorizedPages) {
            return $this->lexicalResults($query, $projectId, $scope, $seesTransverse, $limit, self::REASON_NO_VECTORIZED_PAGES);
        }

        return [
            'mode' => self::MODE_SEMANTIC,
            'reason' => null,
            'results' => $this->semanticResults($vector, $projectId, $scope, $seesTransverse, $limit),
        ];
    }

    public function asController(ActionRequest $request, KnowledgePageResponder $responder): Response
    {
        $workspace = app(WorkspaceContext::class)->getOrFail();
        $data = $request->validated();

        $search = $this->search(
            $workspace,
            $data['q'],
            $data['project_id'] ?? null,
            (int) ($data['limit'] ?? 10),
            $request->user(),
        );

        return $responder->toResponse($request, array_merge(ShowKnowledgePage::run($workspace, null, $request->user()), [
            'query' => $data['q'],
            'results' => $search['results'],
            'searchMode' => $search['mode'],
            'searchUnavailable' => $search['mode'] === self::MODE_LEXICAL,
        ]));
    }

    /**
     * The actor's search perimeter: a scoped visitor's project ids, null
     * for a trusted internal object run (HTTP and MCP callers always pass
     * the actor), plus whether transverse pages ride along — a full member
     * keeps them, a guest does not.
     *
     * @return array{0: list<string>|null, 1: bool}
     */
    private function scopeFor(?User $user): array
    {
        $context = app(WorkspaceContext::class);

        $scope = $user instanceof User
            ? $context->accessibleProjectIds($user)
            : null;

        return [$scope, ! $user instanceof User || $context->seesTransverseKnowledgePages($user)];
    }

    /**
     * @param  list<string>|null  $scope
     */
    private function assertProjectInScope(?array $scope, ?string $projectId): void
    {
        if ($scope !== null && $projectId !== null && ! in_array($projectId, $scope, true)) {
            throw ValidationException::withMessages([
                'project_id' => [__('validation.knowledge.project_out_of_scope')],
            ]);
        }
    }

    /**
     * The base page query carrying the exact access filters of both search
     * modes: optional project restriction, the perimeter's projects, and
     * the transverse pages when the actor sees them. Soft-deleted pages
     * stay excluded through the model's global scopes.
     *
     * @param  list<string>|null  $scope
     * @return Builder<KnowledgePage>
     */
    private function scopedPages(?string $projectId, ?array $scope, bool $seesTransverse): Builder
    {
        return KnowledgePage::query()
            ->when($projectId !== null, fn (Builder $builder) => $builder->where('project_id', $projectId))
            ->when($scope !== null, fn (Builder $builder) => $builder->where(function (Builder $builder) use ($scope, $seesTransverse): void {
                $builder->whereIn('project_id', $scope);

                if ($seesTransverse) {
                    $builder->orWhereNull('project_id');
                }
            }));
    }

    /**
     * The semantic ranking: pgvector in production, native sqlite-vector
     * when configured, or the legacy PHP cosine fallback.
     *
     * @param  array<int, float>  $vector
     * @param  list<string>|null  $scope
     * @return array<int, array<string, mixed>>
     */
    private function semanticResults(array $vector, ?string $projectId, ?array $scope, bool $seesTransverse, int $limit): array
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            // The raw select yields stdClass rows: re-fetch the ranked pages
            // as models so ancestorChain() can walk the parent relation.
            $ranked = $this->pgsqlRankedQuery($vector, $projectId, $scope, $seesTransverse)
                ->limit($limit)
                ->get();
            $pages = KnowledgePage::query()
                ->whereIn('id', $ranked->pluck('id'))
                ->get()
                ->keyBy('id');

            return $ranked
                ->map(fn ($row): array => [
                    'id' => $row->id,
                    'title' => $row->title,
                    'excerpt' => $this->excerpt($row->body),
                    'score' => round((float) $row->similarity, 4),
                    'projectId' => $row->project_id,
                    'parentChain' => $pages->get($row->id)?->ancestorChain() ?? [],
                ])
                ->all();
        }

        if (SqliteVectorMode::enabled()) {
            return $this->sqliteSemanticResults($vector, $projectId, $scope, $seesTransverse, $limit);
        }

        return $this->vectorizedPages($projectId, $scope, $seesTransverse)
            ->get()
            ->map(fn (KnowledgePage $page): array => [
                'page' => $page,
                'score' => $this->cosine($vector, $page->embedding ?? []),
            ])
            ->sortByDesc('score')
            ->values()
            ->take($limit)
            ->map(fn (array $ranked): array => [
                'id' => $ranked['page']->id,
                'title' => $ranked['page']->title,
                'excerpt' => $this->excerpt($ranked['page']->body),
                'score' => round($ranked['score'], 4),
                'projectId' => $ranked['page']->project_id,
                'parentChain' => $ranked['page']->ancestorChain(),
            ])
            ->all();
    }

    /**
     * @param  array<int, float>  $vector
     * @param  list<string>|null  $scope
     * @return array<int, array<string, mixed>>
     */
    private function sqliteSemanticResults(array $vector, ?string $projectId, ?array $scope, bool $seesTransverse, int $limit): array
    {
        $candidateIds = $this->vectorizedPages($projectId, $scope, $seesTransverse)
            ->pluck('id')
            ->all();
        $ranked = app(SqliteVectorSearch::class)->rank($vector, $candidateIds, $limit);

        if ($ranked === []) {
            return [];
        }

        $pages = $this->scopedPages($projectId, $scope, $seesTransverse)
            ->whereIn('id', array_column($ranked, 'id'))
            ->get()
            ->keyBy('id');
        $results = [];

        foreach ($ranked as $row) {
            $page = $pages->get($row['id']);

            if (! $page instanceof KnowledgePage) {
                continue;
            }

            $results[] = [
                'id' => $page->id,
                'title' => $page->title,
                'excerpt' => $this->excerpt($page->body),
                'score' => round(1 - $row['distance'], 4),
                'projectId' => $page->project_id,
                'parentChain' => $page->ancestorChain(),
            ];
        }

        return $results;
    }

    /**
     * @param  list<string>|null  $scope
     * @return Builder<KnowledgePage>
     */
    private function vectorizedPages(?string $projectId, ?array $scope, bool $seesTransverse): Builder
    {
        $query = $this->scopedPages($projectId, $scope, $seesTransverse)
            ->whereNotNull('embedding');

        if (SqliteVectorMode::enabled()) {
            $query->whereRaw("typeof(embedding) = 'blob'");
        }

        return $query;
    }

    /**
     * The keyword fallback: case-insensitive matching on title and body
     * over every active page of the perimeter (not only the vectorized
     * ones — that is the point of `no_vectorized_pages`). The SQL stays
     * portable across sqlite and PostgreSQL (no ILIKE); ranking happens in
     * PHP: title hits before body hits, then more matched terms, then most
     * recently updated. Score is a 0-1 lexical relevance rounded to four
     * decimals.
     *
     * @param  list<string>|null  $scope
     * @return array{mode: string, reason: ?string, results: array<int, array<string, mixed>>}
     */
    private function lexicalResults(string $query, ?string $projectId, ?array $scope, bool $seesTransverse, int $limit, string $reason): array
    {
        $terms = $this->lexicalTerms($query);

        if ($terms === []) {
            return ['mode' => self::MODE_LEXICAL, 'reason' => $reason, 'results' => []];
        }

        $escaped = array_map($this->escapeLike(...), $terms);

        $results = $this->scopedPages($projectId, $scope, $seesTransverse)
            ->where(function (Builder $builder) use ($escaped): void {
                foreach ($escaped as $like) {
                    $builder->orWhere(function (Builder $termGroup) use ($like): void {
                        $pattern = '%'.$like.'%';

                        $termGroup
                            ->whereRaw("LOWER(title) LIKE ? ESCAPE '\\'", [$pattern])
                            ->orWhereRaw("LOWER(body) LIKE ? ESCAPE '\\'", [$pattern]);
                    });
                }
            })
            ->get()
            ->map(function (KnowledgePage $page) use ($terms): array {
                $titleLower = mb_strtolower($page->title);
                $bodyLower = mb_strtolower($page->body);

                $titleHits = 0;
                $bodyHits = 0;

                foreach ($terms as $term) {
                    if (str_contains($titleLower, $term)) {
                        $titleHits++;
                    } elseif (str_contains($bodyLower, $term)) {
                        $bodyHits++;
                    }
                }

                return [
                    'page' => $page,
                    'titleHits' => $titleHits,
                    'matchedTerms' => $titleHits + $bodyHits,
                    'score' => round(($titleHits * 2 + $bodyHits) / (count($terms) * 3), 4),
                ];
            })
            ->filter(fn (array $row): bool => $row['matchedTerms'] > 0)
            ->values()
            ->sort(function (array $a, array $b): int {
                if ($a['titleHits'] !== $b['titleHits']) {
                    return $b['titleHits'] <=> $a['titleHits'];
                }

                if ($a['matchedTerms'] !== $b['matchedTerms']) {
                    return $b['matchedTerms'] <=> $a['matchedTerms'];
                }

                return ($b['page']->updated_at?->getTimestamp() ?? 0) <=> ($a['page']->updated_at?->getTimestamp() ?? 0);
            })
            ->take($limit)
            ->map(fn (array $row): array => [
                'id' => $row['page']->id,
                'title' => $row['page']->title,
                'excerpt' => $this->excerpt($row['page']->body),
                'score' => $row['score'],
                'projectId' => $row['page']->project_id,
                'parentChain' => $row['page']->ancestorChain(),
            ])
            ->values()
            ->all();

        return ['mode' => self::MODE_LEXICAL, 'reason' => $reason, 'results' => $results];
    }

    /**
     * Mots vides écartés de la sélection lexicale — compacts, fr + en :
     * ils ne portent aucun sens cherchable et noyeraient les six termes.
     */
    private const STOP_WORDS = [
        // fr
        'le', 'la', 'les', 'de', 'des', 'du', 'un', 'une', 'et', 'en', 'au', 'aux',
        'est', 'sont', 'était', 'étaient', 'ont', 'il', 'elle', 'ils', 'elles', 'on',
        'nous', 'vous', 'je', 'tu', 'ce', 'cet', 'cette', 'ces', 'se', 'ses', 'son',
        'sa', 'ne', 'pas', 'plus', 'ou', 'où', 'que', 'qui', 'quoi', 'quel', 'quelle',
        'quels', 'quelles', 'comment', 'pourquoi', 'quand', 'pour', 'avec', 'dans',
        'sur', 'par', 'entre', 'sans', 'sous', 'si', 'mais', 'donc', 'car', 'comme',
        'aussi', 'selon', 'via', 'chaque', 'tout', 'toute', 'tous', 'toutes', 'être',
        'faire', 'fait', 'peut', 'doit', 'doivent',
        // en
        'the', 'a', 'an', 'of', 'to', 'in', 'on', 'for', 'with', 'and', 'or', 'by',
        'at', 'from', 'that', 'this', 'these', 'those', 'is', 'are', 'was', 'were',
        'be', 'been', 'it', 'its', 'how', 'what', 'which', 'who', 'when', 'where',
        'why', 'do', 'does', 'did', 'can', 'could', 'should', 'would', 'will', 'may',
        'might', 'must', 'not', 'into', 'about',
    ];

    /** Maximum of lexical terms kept from one query. */
    private const MAX_LEXICAL_TERMS = 6;

    /**
     * The search terms of a natural-language question: split on whitespace
     * and apostrophes, lowered, surrounding punctuation trimmed, stop words
     * discarded, hollow compounds discarded, six informative terms kept at
     * most in order of appearance. "comment les e-mails sont-ils envoyés,
     * quel transport de mail, MailHog en staging" therefore keeps "e-mails,
     * envoyés, transport, mail, mailhog, staging" instead of the first five
     * raw tokens.
     *
     * @return list<string>
     */
    private function lexicalTerms(string $query): array
    {
        /** @var list<string> $raw */
        $raw = preg_split("/[\s'’]+/u", mb_strtolower(trim($query))) ?: [];

        $terms = [];

        foreach ($raw as $term) {
            /** @var string $term */
            $term = preg_replace('/^\p{P}+|\p{P}+$/u', '', $term) ?? $term;

            if (mb_strlen($term) < 2 || in_array($term, self::STOP_WORDS, true)) {
                continue;
            }

            if (str_contains($term, '-') && $this->isHollowCompound($term)) {
                continue;
            }

            $terms[] = $term;

            if (count($terms) === self::MAX_LEXICAL_TERMS) {
                break;
            }
        }

        return $terms;
    }

    /**
     * A hyphenated compound is hollow when every one of its parts is a stop
     * word or a single character ("sont-ils", "peut-on"): it carries no
     * searchable meaning. One meaningful part keeps the term ("e-mails").
     */
    private function isHollowCompound(string $term): bool
    {
        foreach (explode('-', $term) as $part) {
            if (mb_strlen($part) >= 2 && ! in_array($part, self::STOP_WORDS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Escape the LIKE wildcards so a user-typed `%` or `_` matches itself.
     */
    private function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * Production ranking path: pgvector cosine distance (`<=>`) — nearest
     * first, score = 1 - distance. Kept in one place so the grammar stays
     * assertable from the sqlite test suite.
     *
     * @param  array<int, float>  $vector
     * @param  list<string>|null  $scope
     * @return Builder<KnowledgePage>
     */
    protected function pgsqlRankedQuery(array $vector, ?string $projectId = null, ?array $scope = null, bool $seesTransverse = false): Builder
    {
        $encoded = json_encode($vector) ?: '[]';

        return $this->scopedPages($projectId, $scope, $seesTransverse)
            ->whereNotNull('embedding')
            ->selectRaw('knowledge_pages.id, knowledge_pages.title, knowledge_pages.body, knowledge_pages.project_id, 1 - (embedding <=> ?::vector) as similarity', [$encoded])
            ->orderByRaw('embedding <=> ?::vector', [$encoded]);
    }

    /**
     * Exact cosine similarity between two sparse-or-dense float vectors.
     *
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     */
    private function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        $count = min(count($a), count($b));
        for ($i = 0; $i < $count; $i++) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }

        if ($normA === 0.0 || $normB === 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }

    /**
     * Head excerpt of a page body, cut cleanly on a word boundary.
     */
    private function excerpt(string $body, int $length = 280): string
    {
        /** @var string $text */
        $text = preg_replace('/\s+/', ' ', trim($body)) ?? $body;

        if (mb_strlen($text) <= $length) {
            return $text;
        }

        $cut = mb_substr($text, 0, $length);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space)).' …';
    }
}
