<?php

namespace App\Support;

use App\Models\KnowledgePage;
use App\Models\Project;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * The living pages of one project, in the order a document reads them:
 * roots first, then each page's children in depth, siblings in the
 * alphabetical order of the sidebar.
 *
 * Each page comes with the pages above it, so a breadcrumb can be printed
 * without another database round trip.
 */
class KnowledgeExportPages
{
    /**
     * @return list<array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>
     */
    public static function of(Project $project): array
    {
        // Soft-deleted pages are kept out by the model's own scope; the
        // alphabetical order is the database's, exactly like the sidebar.
        $pages = KnowledgePage::query()
            ->where('project_id', $project->getKey())
            ->orderBy('title')
            ->orderBy('id')
            ->get();

        return self::ordered($pages);
    }

    /**
     * One page in the flat shape the documents read, its living ancestors
     * spelled out: a page whose ancestor left the tree (trashed) is read
     * at the root level, like the document rendered in one piece. Shared
     * by the queued jobs, which render and assemble each section of the
     * asynchronous export with the exact same rule.
     *
     * @return array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}
     */
    public static function ofPage(KnowledgePage $page): array
    {
        try {
            $chain = $page->ancestorChain();
        } catch (ModelNotFoundException) {
            // An ancestor sits in the trash: the page reads at the root.
            $chain = [];
        }

        return [
            'id' => $page->id,
            'title' => $page->title,
            'body' => $page->body,
            'ancestors' => array_column($chain, 'title'),
            'ancestorIds' => array_column($chain, 'id'),
        ];
    }

    /**
     * Flatten the tree, depth first.
     *
     * A page whose parent is out of the set (in the trash, since the whole
     * project is loaded) is read at the root level, like the ZIP backup
     * does. The walk is guarded against a cycle, so no page is ever
     * silently left out.
     *
     * @param  Collection<int, KnowledgePage>  $pages  Sorted by title.
     * @return list<array{id: string, title: string, body: string, ancestors: list<string>, ancestorIds: list<string>}>
     */
    private static function ordered(Collection $pages): array
    {
        $childrenOf = $pages->groupBy('parent_id');
        $ids = $pages->pluck('id')->flip();
        $entries = [];
        $visited = [];

        $walk = function (KnowledgePage $page, array $ancestorIds, array $ancestors) use (&$walk, $childrenOf, &$entries, &$visited): void {
            if (isset($visited[$page->id])) {
                return;
            }

            $visited[$page->id] = true;
            $entries[] = [
                'id' => $page->id,
                'title' => $page->title,
                'body' => $page->body,
                'ancestors' => $ancestors,
                'ancestorIds' => $ancestorIds,
            ];

            foreach ($childrenOf->get($page->id, collect()) as $child) {
                $walk($child, [...$ancestorIds, $page->id], [...$ancestors, $page->title]);
            }
        };

        foreach ($pages as $page) {
            if ($page->parent_id === null || ! $ids->has($page->parent_id)) {
                $walk($page, [], []);
            }
        }

        // Only a cycle among parents (corrupt data: the application refuses
        // one) leaves pages unvisited: they are read as roots.
        foreach ($pages as $page) {
            $walk($page, [], []);
        }

        return $entries;
    }
}
