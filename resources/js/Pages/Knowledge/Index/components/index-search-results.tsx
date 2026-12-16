import type { ProjectOption } from '@/components/knowledge-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';
import { ChevronRight, Globe, Plus, Search } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { projectName } from '../index-methods';
import type { SearchResult } from '../index-types';

type IndexSearchResultsProps = {
    results: SearchResult[];
    query?: string;
    searchMode?: 'semantic' | 'lexical';
    projectFilter?: string | null;
    projects: ProjectOption[];
    /** Route to the dedicated full-screen creation page, with optional prefills. */
    openCreating: (init?: { title?: string; projectId?: string; parentId?: string }) => void;
    /** Empties the search box, back to the (project-filtered) index. */
    onClearSearch: () => void;
};

/**
 * Splits an excerpt into literal-match parts: tokens of the query are
 * kept as highlight markers, the rest as plain text. Returns React nodes —
 * never HTML — so nothing is injected raw into the DOM.
 */
function highlightExcerpt(excerpt: string, query: string): React.ReactNode[] {
    const tokens = query
        .trim()
        .split(/\s+/)
        .filter((token) => token.length >= 2)
        .map((token) => token.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));

    if (tokens.length === 0 || excerpt.trim() === '') {
        return [excerpt];
    }

    const pattern = new RegExp(`(${tokens.join('|')})`, 'gi');
    return excerpt.split(pattern).map((part, index) =>
        index % 2 === 1 ? (
            <mark key={index} className="rounded bg-primary/20 px-0.5 text-foreground">
                {part}
            </mark>
        ) : (
            <span key={index}>{part}</span>
        ),
    );
}

/** Breadcrumb path of a result: project (or transverse) then ancestors. */
function ResultPath({ result }: { result: SearchResult }) {
    const { t } = useTranslation();
    const chain = result.parentChain ?? [];

    if (result.projectId === null && chain.length === 0) {
        return null;
    }

    return (
        <p className="mt-1 flex min-w-0 flex-wrap items-center gap-1 text-xs text-muted-foreground">
            {result.projectId === null ? (
                <span className="flex items-center gap-1">
                    <Globe className="size-3 shrink-0" aria-hidden />
                    {t('knowledge.crossWorkspace')}
                </span>
            ) : null}
            {chain.map((ancestor, index) => (
                <span
                    key={ancestor.id}
                    className={result.projectId === null || index > 0 ? 'flex items-center gap-1' : undefined}
                >
                    {result.projectId === null || index > 0 ? (
                        <ChevronRight className="size-3 shrink-0" aria-hidden />
                    ) : null}
                    <span className="max-w-40 truncate">{ancestor.title}</span>
                </span>
            ))}
        </p>
    );
}

/** Results of a knowledge search, or its no-match empty state. */
export function IndexSearchResults({
    results,
    query,
    searchMode,
    projectFilter,
    projects,
    openCreating,
    onClearSearch,
}: IndexSearchResultsProps) {
    const { t } = useTranslation();

    return (
        <section aria-label={t('knowledge.searchAria')}>
            <div className="mb-3 flex items-center gap-2">
                <h2 className="text-base font-semibold">
                    {t('knowledge.resultsFor', { query })}
                </h2>
                <span className="rounded-full bg-secondary px-2 py-0.5 font-mono text-[11px] text-muted-foreground tabular-nums">
                    {results.length}
                </span>
                {searchMode === 'lexical' ? (
                    <Badge
                        variant="outline"
                        className="gap-1 font-normal text-muted-foreground"
                    >
                        <Search className="size-3" aria-hidden />
                        {t('knowledge.lexicalBadge')}
                    </Badge>
                ) : null}
            </div>
            {results.length === 0 ? (
                <div className="rounded-xl border border-dashed px-4 py-12 text-center">
                    <Search
                        className="mx-auto size-8 text-muted-foreground/50"
                        aria-hidden
                    />
                    <p className="mt-3 font-medium">
                        {t('knowledge.noMatchingPages')}
                    </p>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {t('knowledge.noMatchingHint')}
                    </p>
                    <div className="mt-4 flex flex-wrap items-center justify-center gap-2">
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                openCreating({ title: query ?? '' })
                            }
                        >
                            <Plus aria-hidden />
                            {t('knowledge.createPageWithTitle', {
                                title: query ?? '',
                            })}
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={onClearSearch}
                        >
                            {t('knowledge.clearSearch')}
                        </Button>
                    </div>
                </div>
            ) : (
                <ul className="grid gap-3">
                    {results.map((result) => (
                        <li key={result.id}>
                            <Link
                                href={
                                    projectFilter
                                        ? route('knowledge.show', { page: result.id, project: projectFilter })
                                        : route('knowledge.show', result.id)
                                }
                                className="block rounded-xl border bg-card p-4 transition-colors hover:border-primary/45"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">{result.title}</span>
                                    {result.projectId ? (
                                        <Badge variant="secondary">
                                            {projectName(projects, result.projectId)}
                                        </Badge>
                                    ) : null}
                                    {searchMode !== 'lexical' ? (
                                        <Badge
                                            variant="outline"
                                            className="ml-auto font-mono text-[11px] tabular-nums"
                                            title={result.score.toFixed(3)}
                                        >
                                            {Math.round(result.score * 100)}%
                                        </Badge>
                                    ) : null}
                                </div>
                                <ResultPath result={result} />
                                <p className="mt-1.5 text-sm text-muted-foreground">
                                    {highlightExcerpt(result.excerpt, query ?? '')}
                                </p>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
