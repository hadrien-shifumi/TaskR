import { KnowledgeSidebar } from '@/components/knowledge-sidebar';
import { Banner } from '@/components/banner';
import { FilterBar } from '@/components/filter-bar';
import { FlashBanner } from '@/components/flash-banner';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Download, Plus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { IndexDeleteDialog } from './components/index-delete-dialog';
import { IndexEmptyStates } from './components/index-empty-states';
import { IndexExportsPanel } from './components/index-exports-panel';
import { IndexPageContent } from './components/index-page-content';
import { IndexSearchResults } from './components/index-search-results';
import { isExportActive } from './index-methods';
import type { PageProps } from './index-types';

/**
 * Knowledge base index: the sidebar tree (scope select, drag & drop
 * re-parenting), the open page's reader/editor, semantic search riding
 * partial reloads and the project-scoped PDF export.
 */
export default function KnowledgeIndex() {
    const { pages, projects, selected, projectFilter, query, results, searchUnavailable, searchMode, exports } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    const [deleting, setDeleting] = useState(false);
    const [search, setSearch] = useState(query ?? '');

    const searchInputRef = useRef<HTMLInputElement>(null);

    const selectedId = selected?.id ?? null;

    /** Route to the dedicated full-screen creation page, with optional prefills. */
    const openCreating = (init?: { title?: string; projectId?: string; parentId?: string }) => {
        const params: Record<string, string> = {};
        if (init?.title) {
            params.title = init.title;
        }
        if (init?.projectId) {
            params.project = init.projectId;
        }
        if (init?.parentId) {
            params.parent = init.parentId;
        }
        router.get(route('knowledge.create', params));
    };

    /** Sets the sidebar project filter; an empty value removes the param.
     *  Partial reload: the tree, the selection and the filter refetch, the
     *  rest of the shell stays behind. */
    const setProjectFilter = (value: string) => {
        const params: Record<string, string> = {};
        if (value) {
            params.project = value;
        }
        router.get(route('knowledge.index'), params, {
            preserveState: true,
            preserveScroll: true,
            only: ['pages', 'selected', 'projectFilter', 'exports'],
        });
    };

    // The PDF export is a project-scope action: it exists only while the
    // sidebar filter is one of the reader's projects — never without a
    // scope, never on the transverse scope. It sits in the page actions,
    // so it stays reachable with or without an open page.
    const exportProject = projectFilter
        ? projects.find((project) => project.id === projectFilter)
        : undefined;

    // One export at a time per project (server dedup): the button locks
    // while a request is pending or rendering, the panel follows the work.
    const exportInProgress = (exports ?? []).some(isExportActive);

    // The export request is a one-field form: the scope rides the body and
    // stays in step with the sidebar filter, the Inertia error bag carries
    // the server's refusal message.
    const exportForm = useForm<{ project: string }>({ project: exportProject?.id ?? '' });

    useEffect(() => {
        exportForm.setData('project', exportProject?.id ?? '');
        // eslint-disable-next-line react-hooks/exhaustive-deps -- useForm returns a stable instance.
    }, [exportProject?.id]);

    /** Asks for the knowledge base of the scoped project to be exported as
     *  a PDF document: the request is recorded server-side, the rendering
     *  runs in the background. A refusal (a project without any page)
     *  shows the server's localized message through the error bag. */
    const requestExport = () => {
        if (!exportProject) return;

        exportForm.post(route('knowledge.export'), { preserveScroll: true });
    };

    // Debounced semantic search: fires 400 ms after the last keystroke, with
    // the active sidebar project filter riding along (`project_id` is the
    // param SearchKnowledge validates). Emptying the box returns to the
    // project-filtered index. Partial reloads touch only the search props, so
    // the sidebar tree and filter survive the round trip untouched.
    useEffect(() => {
        const timer = setTimeout(() => {
            if (search === (query ?? '')) {
                return;
            }
            if (search.trim() === '') {
                router.get(
                    route('knowledge.index'),
                    projectFilter ? { project: projectFilter } : {},
                    {
                        preserveState: true,
                        preserveScroll: true,
                        only: ['query', 'results', 'searchUnavailable', 'searchMode'],
                    },
                );
                return;
            }
            router.get(
                route('knowledge.search'),
                { q: search, ...(projectFilter ? { project_id: projectFilter } : {}) },
                {
                    preserveState: true,
                    preserveScroll: true,
                    only: ['query', 'results', 'searchUnavailable', 'searchMode'],
                },
            );
        }, 400);
        return () => clearTimeout(timer);
    }, [search]);

    // Navigation resync: the URL query prop is the source of truth for the box.
    useEffect(() => {
        setSearch(query ?? '');
    }, [query]);

    // Keyboard shortcuts: "/" focuses the search (unless typing in a field
    // or a dialog is open), Escape clears it and gives focus back. The
    // editor and dialogs catch their own keys first.
    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            const target = event.target as HTMLElement | null;
            const isTypingTarget =
                target !== null &&
                (target.tagName === 'INPUT' ||
                    target.tagName === 'TEXTAREA' ||
                    target.isContentEditable);

            if (event.key === '/' && !isTypingTarget) {
                if (document.querySelector('[role="dialog"]')) {
                    return;
                }
                event.preventDefault();
                searchInputRef.current?.focus();
                searchInputRef.current?.select();
                return;
            }

            if (
                event.key === 'Escape' &&
                target === searchInputRef.current &&
                search !== ''
            ) {
                event.preventDefault();
                setSearch('');
                searchInputRef.current?.blur();
            }
        };

        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [search]);

    /**
     * Sidebar drag & drop: re-parent only, never re-project — the move
     * endpoint refuses a parent of another project, the client already
     * blocked self/descendant/cross-project drops.
     */
    const movePage = (pageId: string, parentId: string | null) => {
        router.patch(route('knowledge.move', pageId), { parent_id: parentId }, {
            preserveScroll: true,
        });
    };

    return (
        <AppLayout
            title={t('knowledge.title')}
            subtitle={workspace?.name}
            actions={
                <>
                    {exportProject ? (
                        <span className="flex items-center gap-2">
                            {exportInProgress ? (
                                <span
                                    data-test="knowledge-export-in-progress"
                                    className="text-xs text-muted-foreground"
                                >
                                    {t('knowledge.export.inProgress')}
                                </span>
                            ) : null}
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={requestExport}
                                disabled={exportForm.processing || exportInProgress}
                                data-test="knowledge-export-pdf"
                            >
                                <Download aria-hidden />
                                {t('knowledge.export.button')}
                            </Button>
                        </span>
                    ) : null}
                    <Button size="sm" onClick={() => router.get(route('knowledge.create'))}>
                        <Plus />
                        {t('knowledge.newPage')}
                    </Button>
                </>
            }
        >
            <Head title={t('knowledge.title')} />

            <FlashBanner />

            {exportForm.errors.project ? (
                <p role="alert" data-test="export-error" className="mb-4 text-sm text-destructive">
                    {exportForm.errors.project}
                </p>
            ) : null}

            <FilterBar
                search={search}
                onSearchChange={setSearch}
                searchPlaceholder={t('knowledge.searchPlaceholder')}
                searchAriaLabel={t('knowledge.searchAria')}
                searchClassName="w-full sm:w-72"
                searchInputRef={searchInputRef}
                visible={results !== undefined ? results.length : pages.length}
                total={pages.length}
            />

            {exports !== undefined && exportProject ? <IndexExportsPanel exports={exports} /> : null}

            {searchUnavailable ? (
                <Banner variant="warning" className="mb-4">
                    {t('knowledge.searchUnavailable')}
                </Banner>
            ) : null}

            <div className="grid items-start gap-6 lg:grid-cols-[22rem_1fr]">
                <KnowledgeSidebar
                    pages={pages}
                    projects={projects}
                    selectedId={selectedId}
                    projectFilter={projectFilter ?? ''}
                    onProjectFilterChange={setProjectFilter}
                    onCreatePage={() =>
                        openCreating({
                            projectId:
                                projectFilter && projectFilter !== 'transverse'
                                    ? projectFilter
                                    : '',
                        })
                    }
                    onCreatePageInProject={(projectId) => openCreating({ projectId: projectId ?? '' })}
                    onMovePage={movePage}
                />

                <div className="min-w-0">
                    {results !== undefined ? (
                        <IndexSearchResults
                            results={results}
                            query={query}
                            searchMode={searchMode}
                            projectFilter={projectFilter}
                            projects={projects}
                            openCreating={openCreating}
                            onClearSearch={() => setSearch('')}
                        />
                    ) : null}

                    {selected ? (
                        <IndexPageContent
                            selected={selected}
                            pages={pages}
                            projects={projects}
                            projectFilter={projectFilter}
                            results={results}
                            openCreating={openCreating}
                            onDelete={() => setDeleting(true)}
                        />
                    ) : results === undefined ? (
                        <IndexEmptyStates
                            pages={pages}
                            projectFilter={projectFilter}
                            projects={projects}
                            openCreating={openCreating}
                        />
                    ) : null}
                </div>
            </div>

            <IndexDeleteDialog
                open={deleting}
                onClose={() => setDeleting(false)}
                selected={selected}
            />
        </AppLayout>
    );
}
