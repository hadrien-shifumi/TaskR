import type { PageRef, ProjectOption } from '@/components/knowledge-sidebar';
import { KnowledgeParentPicker } from '@/components/knowledge-parent-picker';
import { MarkdownView, extractHeadings } from '@/components/ui/markdown-view';
// TipTap (the markdown editor's engine) is a heavy dependency: it rides a
// lazy chunk loaded on first editor open, not with the page bundle.
const MarkdownEditor = lazy(() =>
    import('@/components/ui/markdown-editor').then((m) => ({ default: m.MarkdownEditor })),
);
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Link, router, useForm } from '@inertiajs/react';
import {
    ChevronRight,
    Clock,
    FileText,
    Folder,
    Globe,
    History,
    Pencil,
    Plus,
    Trash2,
    TriangleAlert,
    User,
    X,
} from 'lucide-react';
import { lazy, Suspense, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { formatDate, formatRelativeDate } from '@/lib/format-date';
import { countMarkdownWords, readingMinutes } from '@/lib/word-count';
import { cn } from '@/lib/utils';
import { discardDraft, emptyForm, NO_PROJECT, projectName, readDraft, writeDraft } from '../index-methods';
import type { KnowledgeDraft } from '../index-methods';
import type { ConflictInfo, SearchResult, SelectedPage } from '../index-types';
import { OnThisPage } from './index-on-this-page';

type IndexPageContentProps = {
    /** Page currently open — the reader or the editor renders its payload. */
    selected: SelectedPage;
    pages: PageRef[];
    projects: ProjectOption[];
    projectFilter?: string | null;
    /** Search results while a search is active; shifts the panel below them. */
    results?: SearchResult[];
    /** Route to the dedicated full-screen creation page, with optional prefills. */
    openCreating: (init?: { title?: string; projectId?: string; parentId?: string }) => void;
    /** Opens the page-level delete confirmation dialog. */
    onDelete: () => void;
};

/**
 * The open page: its reader (article, breadcrumbs header, reading meta,
 * child pages, "On this page" TOC) and its full-page editor. The editor
 * owns the whole editing state machine — form, write/split/preview view,
 * folded options, safety draft, 409 conflict — because its trigger (the
 * reader header's edit button) sits in the sibling branch.
 */
export function IndexPageContent({
    selected,
    pages,
    projects,
    projectFilter,
    results,
    openCreating,
    onDelete,
}: IndexPageContentProps) {
    const { t } = useTranslation();

    const [editing, setEditing] = useState(false);
    const [conflict, setConflict] = useState<ConflictInfo | null>(null);
    const [baseUpdatedAt, setBaseUpdatedAt] = useState<string | null>(null);
    // Full-page editor: write / split / preview view, and the folded
    // "Options" section (project + parent).
    const [editMode, setEditMode] = useState<'write' | 'split' | 'preview'>('write');
    const [optionsOpen, setOptionsOpen] = useState(false);
    const [draftProposal, setDraftProposal] = useState<KnowledgeDraft | null>(null);

    const editForm = useForm({ ...emptyForm });

    // Headings of the selected page — anchors for the "On this page" TOC.
    const headings = useMemo(
        () => (selected ? extractHeadings(selected.body) : []),
        [selected],
    );

    // Reading metadata of the article footer: prose words of the markdown
    // body (syntax stripped) drive the estimated reading time.
    const wordCount = useMemo(
        () => (selected ? countMarkdownWords(selected.body) : 0),
        [selected],
    );

    /**
     * Title of a parent candidate for the picker's input. The sidebar
     * list is project-filtered: when the parent sits outside the active
     * filter, the open page's own breadcrumb chain still names it.
     */
    const parentTitle = (parentId: string | null): string | null => {
        if (!parentId) {
            return null;
        }
        const fromList = pages.find((page) => page.id === parentId)?.title;
        if (fromList) {
            return fromList;
        }
        if (selected && parentId === selected.parentId) {
            return selected.parentChain.at(-1)?.title ?? null;
        }
        return null;
    };

    /** Opens the full-page editor; a differing local draft is proposed, never forced. */
    const openEdit = () => {
        if (!selected) return;

        // The conflict reference is always the page as it stands now —
        // never the draft's, which carries title and body only.
        setBaseUpdatedAt(selected.updatedAt);
        setConflict(null);
        setEditMode('write');
        setOptionsOpen(false);
        editForm.setData({
            title: selected.title,
            body: selected.body,
            project_id: selected.projectId ?? '',
            parent_id: selected.parentId ?? '',
        });

        const stored = readDraft(selected.id);
        setDraftProposal(
            stored && (stored.title !== selected.title || stored.body !== selected.body)
                ? stored
                : null,
        );
        setEditing(true);
    };

    // Draft auto-save: 500 ms after the last change, the title and body
    // land in the browser storage so an accidental close loses nothing.
    // The draft is purged on a successful save (see submitEdit).
    useEffect(() => {
        if (!editing || !selected) {
            return;
        }
        const timer = setTimeout(() => {
            writeDraft(selected.id, editForm.data.title, editForm.data.body);
        }, 500);
        return () => clearTimeout(timer);
    }, [editing, selected, editForm.data.title, editForm.data.body]);

    const submitEdit = (forceOverwrite = false) => {
        if (!selected) return;

        editForm.transform((data) => ({
            title: data.title,
            body: data.body,
            project_id: data.project_id || null,
            parent_id: data.parent_id || null,
            base_updated_at: baseUpdatedAt,
            force_overwrite: forceOverwrite,
        }));

        editForm.patch(route('knowledge.update', selected.id), {
            onSuccess: () => {
                // The save succeeded: the safety draft has done its job.
                discardDraft(selected.id);
                setDraftProposal(null);
                setEditing(false);
                setConflict(null);
                setBaseUpdatedAt(null);
            },
            onError: (errors) => {
                // 409 conflict: Inertia passes the JSON body to onError.
                const conflictData = (errors as Record<string, unknown>)?.conflict as
                    | ConflictInfo
                    | undefined;
                if (conflictData) {
                    setConflict(conflictData);
                }
                // 422 validation errors are set automatically in editForm.errors.
            },
        });
    };

    const projectSelect = (
        form: typeof editForm,
        idPrefix: string,
    ) => (
        <Select
            value={form.data.project_id || NO_PROJECT}
            onValueChange={(v) => {
                if (v !== null) form.setData('project_id', v === NO_PROJECT ? '' : v);
            }}
        >
            <SelectTrigger id={`${idPrefix}-project`} className="w-full">
                <SelectValue>{form.data.project_id ? (projectName(projects, form.data.project_id) ?? t('issues.fields.project')) : t('knowledge.crossWorkspace')}</SelectValue>
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={NO_PROJECT}>{t('knowledge.crossWorkspace')}</SelectItem>
                {projects.map((project) => (
                    <SelectItem key={project.id} value={project.id}>
                        {project.name}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    return (
        <div className={results !== undefined ? 'mt-6' : ''}>
            {conflict ? (
                <div
                    role="alert"
                    className="mb-4 flex items-start gap-2.5 rounded-lg border border-warning/35 bg-warning/10 px-3.5 py-3 text-sm"
                >
                    <TriangleAlert
                        className="mt-0.5 size-4 shrink-0 text-warning"
                        aria-hidden
                    />
                    <div className="min-w-0 flex-1">
                        <p className="font-medium">
                            {t('knowledge.conflict.title')}
                        </p>
                        <p className="mt-1 text-muted-foreground">
                            {t('knowledge.conflict.description', {
                                editor: conflict.lastEditor ?? 'unknown',
                            })}
                        </p>
                        <div className="mt-3 flex gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => submitEdit(true)}
                            >
                                {t('knowledge.conflict.overwrite')}
                            </Button>
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => {
                                    setConflict(null);
                                    router.reload({ only: ['selected'] });
                                }}
                            >
                                {t('knowledge.conflict.reload')}
                            </Button>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={() => setConflict(null)}
                        className="text-muted-foreground transition-colors hover:text-foreground"
                        aria-label={t('knowledge.conflict.dismiss')}
                    >
                        <X className="size-4" aria-hidden />
                    </button>
                </div>
            ) : null}
            {editing ? (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        submitEdit(false);
                    }}
                    className="flex flex-col rounded-xl border bg-card"
                    data-test="knowledge-edit-form"
                >
                    <header className="flex flex-wrap items-center gap-x-2.5 gap-y-2 border-b px-5 py-3.5">
                        <nav
                            aria-label={t('knowledge.breadcrumbAria')}
                            className="flex min-w-0 flex-1 flex-wrap items-center gap-1.5 text-[13px] text-muted-foreground"
                        >
                            {selected.projectId ? (
                                <span className="flex items-center gap-1">
                                    <Folder className="size-3.5 shrink-0" aria-hidden />
                                    {projectName(projects, selected.projectId)}
                                </span>
                            ) : (
                                <span className="flex items-center gap-1">
                                    <Globe className="size-3.5 shrink-0" aria-hidden />
                                    {t('knowledge.crossWorkspace')}
                                </span>
                            )}
                            {selected.parentChain.map((ancestor) => (
                                <span key={ancestor.id} className="flex min-w-0 items-center gap-1.5">
                                    <ChevronRight className="size-3 shrink-0" aria-hidden />
                                    <span className="truncate">{ancestor.title}</span>
                                </span>
                            ))}
                        </nav>
                        <div className="ml-auto flex items-center gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => setEditing(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={editForm.processing}
                                data-test="edit-knowledge-save"
                            >
                                {t('common.save')}
                            </Button>
                        </div>
                        <p className="flex w-full flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-muted-foreground">
                            {selected.lastEditor ? (
                                <span className="flex items-center gap-1.5">
                                    <User className="size-3.5 shrink-0" aria-hidden />
                                    {t('knowledge.editedBy', { name: selected.lastEditor })}
                                </span>
                            ) : null}
                            {selected.updatedAt ? (
                                <span
                                    className="flex items-center gap-1.5"
                                    title={formatDate(selected.updatedAt)}
                                >
                                    <Clock className="size-3.5 shrink-0" aria-hidden />
                                    {formatRelativeDate(selected.updatedAt)}
                                </span>
                            ) : null}
                        </p>
                    </header>
                    {draftProposal ? (
                        <div
                            role="status"
                            data-test="knowledge-draft-banner"
                            className="m-5 mb-0 flex items-start gap-2.5 rounded-lg border border-warning/35 bg-warning/10 px-3.5 py-3 text-sm"
                        >
                            <History
                                className="mt-0.5 size-4 shrink-0 text-warning"
                                aria-hidden
                            />
                            <div className="min-w-0 flex-1">
                                <p className="font-medium">
                                    {t('knowledge.editing.draftFound')}
                                </p>
                                <p className="mt-0.5 text-muted-foreground">
                                    {formatRelativeDate(draftProposal.savedAt)}
                                </p>
                                <div className="mt-2.5 flex gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        data-test="knowledge-draft-restore"
                                        onClick={() => {
                                            editForm.setData({
                                                ...editForm.data,
                                                title: draftProposal.title,
                                                body: draftProposal.body,
                                            });
                                            setDraftProposal(null);
                                        }}
                                    >
                                        {t('knowledge.editing.draftRestore')}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        data-test="knowledge-draft-discard"
                                        onClick={() => {
                                            discardDraft(selected.id);
                                            setDraftProposal(null);
                                        }}
                                    >
                                        {t('knowledge.editing.draftDismiss')}
                                    </Button>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={() => setDraftProposal(null)}
                                className="text-muted-foreground transition-colors hover:text-foreground"
                                aria-label={t('knowledge.conflict.dismiss')}
                            >
                                <X className="size-4" aria-hidden />
                            </button>
                        </div>
                    ) : null}
                    <div className="px-5 pt-5">
                        <label htmlFor="edit-knowledge-title" className="sr-only">
                            {t('issues.fields.title')}
                        </label>
                        <Input
                            id="edit-knowledge-title"
                            value={editForm.data.title}
                            onChange={(e) => editForm.setData('title', e.target.value)}
                            required
                            placeholder={t('issues.fields.title')}
                            aria-invalid={editForm.errors.title ? true : undefined}
                            className="h-auto border-0 bg-transparent px-0 text-xl font-semibold shadow-none focus-visible:ring-0 md:text-2xl"
                        />
                        {editForm.errors.title ? (
                            <p className="text-sm text-destructive">{editForm.errors.title}</p>
                        ) : null}
                    </div>
                    <div className="flex flex-wrap items-center gap-2 px-5 pt-3">
                        <div
                            className="inline-flex rounded-lg border bg-muted/40 p-0.5"
                            role="group"
                            aria-label={t('knowledge.editing.viewLabel')}
                        >
                            {(['write', 'split', 'preview'] as const).map((mode) => (
                                <button
                                    key={mode}
                                    type="button"
                                    onClick={() => setEditMode(mode)}
                                    aria-pressed={editMode === mode}
                                    data-test={`knowledge-edit-view-${mode}`}
                                    className={cn(
                                        'rounded-md px-3 py-1 text-sm transition-colors',
                                        mode === 'split' && 'hidden sm:block',
                                        editMode === mode
                                            ? 'bg-background font-medium text-foreground shadow-sm'
                                            : 'text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {t(`knowledge.editing.mode.${mode}`)}
                                </button>
                            ))}
                        </div>
                    </div>
                    <div className="min-h-0 px-5 pt-3">
                        {editMode === 'write' ? (
                            <div className="flex h-[60vh] min-h-[18rem] flex-col">
                                <Suspense
                                    fallback={
                                        <div className="min-h-48 flex-1 animate-pulse rounded-lg border bg-muted/40" aria-hidden="true" />
                                    }
                                >
                                    <MarkdownEditor
                                        value={editForm.data.body}
                                        onChange={(markdown) => editForm.setData('body', markdown)}
                                        fill
                                    />
                                </Suspense>
                            </div>
                        ) : editMode === 'split' ? (
                            <div className="grid h-[60vh] min-h-[18rem] gap-4 md:grid-cols-2">
                                <div className="flex min-h-0 flex-col max-md:min-h-[14rem]">
                                    <Suspense
                                        fallback={
                                            <div className="min-h-48 flex-1 animate-pulse rounded-lg border bg-muted/40" aria-hidden="true" />
                                        }
                                    >
                                        <MarkdownEditor
                                            value={editForm.data.body}
                                            onChange={(markdown) => editForm.setData('body', markdown)}
                                            fill
                                        />
                                    </Suspense>
                                </div>
                                <div className="min-h-0 overflow-y-auto rounded-lg border px-4 py-3 max-md:min-h-[14rem]">
                                    <MarkdownView value={editForm.data.body} />
                                </div>
                            </div>
                        ) : (
                            <div className="h-[60vh] min-h-[18rem] overflow-y-auto rounded-lg border px-4 py-3">
                                <MarkdownView value={editForm.data.body} />
                            </div>
                        )}
                        {editForm.errors.body ? (
                            <p className="mt-2 text-sm text-destructive">{editForm.errors.body}</p>
                        ) : null}
                    </div>
                    <div className="px-5 py-4">
                        <button
                            type="button"
                            onClick={() => setOptionsOpen((open) => !open)}
                            aria-expanded={optionsOpen}
                            data-test="knowledge-edit-options-toggle"
                            className="flex items-center gap-1.5 text-sm text-muted-foreground transition-colors hover:text-foreground"
                        >
                            <ChevronRight
                                className={cn('size-3.5 transition-transform', optionsOpen && 'rotate-90')}
                                aria-hidden
                            />
                            {t('knowledge.editing.options')}
                        </button>
                        {optionsOpen ? (
                            <div className="mt-3 grid items-start gap-4 rounded-lg border bg-muted/20 p-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="edit-knowledge-project">
                                        {t('issues.fields.project')}
                                    </Label>
                                    {projectSelect(editForm, 'edit-knowledge')}
                                </div>
                                <KnowledgeParentPicker
                                    value={editForm.data.parent_id}
                                    onChange={(id) => editForm.setData('parent_id', id)}
                                    currentTitle={parentTitle(editForm.data.parent_id)}
                                    excludeId={selected.id}
                                    inputId="edit-knowledge-parent"
                                />
                                {editForm.errors.project_id ? (
                                    <p className="text-sm text-destructive">{editForm.errors.project_id}</p>
                                ) : null}
                                {editForm.errors.parent_id ? (
                                    <p className="text-sm text-destructive">{editForm.errors.parent_id}</p>
                                ) : null}
                            </div>
                        ) : null}
                    </div>
                </form>
            ) : (
                <>
                    {headings.length > 0 ? (
                        <div className="mb-4 xl:hidden">
                            <OnThisPage headings={headings} variant="mobile" />
                        </div>
                    ) : null}
                    <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_15rem]">
                        <article className="min-w-0 overflow-hidden rounded-xl border bg-card">
                            {/* Breadcrumb: project + ancestors only — the
                                h2 below carries the title, no repeat. */}
                            <header className="flex flex-wrap items-center gap-x-2.5 gap-y-2 border-b px-5 py-3.5">
                                <nav
                                    aria-label={t('knowledge.breadcrumbAria')}
                                    className="flex w-full flex-wrap items-center gap-1.5 text-[13px] text-muted-foreground"
                                >
                                    {selected.projectId ? (
                                        <span className="flex items-center gap-1">
                                            <Folder className="size-3.5 shrink-0" aria-hidden />
                                            {projectName(projects, selected.projectId)}
                                        </span>
                                    ) : (
                                        <span className="flex items-center gap-1">
                                            <Globe className="size-3.5 shrink-0" aria-hidden />
                                            {t('knowledge.crossWorkspace')}
                                        </span>
                                    )}
                                    {selected.parentChain.map((ancestor) => (
                                        <span key={ancestor.id} className="flex min-w-0 items-center gap-1.5">
                                            <ChevronRight className="size-3 shrink-0" aria-hidden />
                                            <Link
                                                href={
                                                    projectFilter
                                                        ? route('knowledge.show', { page: ancestor.id, project: projectFilter })
                                                        : route('knowledge.show', ancestor.id)
                                                }
                                                className="truncate transition-colors hover:text-foreground"
                                            >
                                                {ancestor.title}
                                            </Link>
                                        </span>
                                    ))}
                                </nav>
                                <div className="ml-auto flex items-center gap-1">
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        data-test="new-sub-page"
                                        onClick={() =>
                                            openCreating({ parentId: selected.id, projectId: selected.projectId ?? '' })
                                        }
                                    >
                                        <Plus aria-hidden />
                                        {t('knowledge.newSubPage')}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() =>
                                            router.get(route('knowledge.versions', selected.id))
                                        }
                                    >
                                        <History aria-hidden />
                                        {t('knowledge.versions.button')}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={openEdit}
                                    >
                                        <Pencil aria-hidden />
                                        {t('issueShow.edit')}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                        onClick={onDelete}
                                    >
                                        <Trash2 aria-hidden />
                                        {t('common.delete')}
                                    </Button>
                                </div>
                                <p className="flex w-full flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-muted-foreground">
                                    {selected.lastEditor ? (
                                        <span className="flex items-center gap-1.5">
                                            <User className="size-3.5 shrink-0" aria-hidden />
                                            {t('knowledge.editedBy', { name: selected.lastEditor })}
                                        </span>
                                    ) : null}
                                    {selected.updatedAt ? (
                                        <span
                                            className="flex items-center gap-1.5"
                                            title={formatDate(selected.updatedAt)}
                                        >
                                            <Clock className="size-3.5 shrink-0" aria-hidden />
                                            {formatRelativeDate(selected.updatedAt)}
                                        </span>
                                    ) : null}
                                </p>
                            </header>
                            <div className="mx-auto max-w-3xl px-5 py-5">
                                <h2 className="text-base font-semibold tracking-tight">
                                    {selected.title}
                                </h2>
                                <MarkdownView value={selected.body} />
                            </div>
                            {/* Reading metadata: prose words and estimated
                                reading time, computed client-side from the
                                raw markdown. */}
                            <footer
                                data-test="knowledge-reading-meta"
                                className="flex flex-wrap items-center gap-x-2 gap-y-1 border-t px-5 py-3 text-xs text-muted-foreground"
                            >
                                <FileText className="size-3.5 shrink-0" aria-hidden />
                                <span data-test="knowledge-word-count">
                                    {wordCount > 1
                                        ? t('knowledge.wordCountPlural', { count: wordCount })
                                        : t('knowledge.wordCount', { count: wordCount })}
                                </span>
                                <span aria-hidden>·</span>
                                <span data-test="knowledge-reading-time">
                                    {t('knowledge.readingTime', { minutes: readingMinutes(wordCount) })}
                                </span>
                            </footer>
                            <ChildPages>{selected.children ?? []}</ChildPages>
                        </article>
                        {headings.length > 0 ? (
                            <div className="hidden xl:block">
                                <OnThisPage headings={headings} variant="desktop" />
                            </div>
                        ) : null}
                    </div>
                </>
            )}
        </div>
    );
}

/** Child pages of the article, as clickable cards — empty section hides. */
function ChildPages({ children: childPages }: { children: PageRef[] }) {
    const { t } = useTranslation();

    if (childPages.length === 0) {
        return null;
    }

    return (
        <section aria-label={t('knowledge.childPages')} className="mt-6 border-t px-5 pb-5 pt-5">
            <h3 className="mb-3 flex items-center gap-2 text-sm font-semibold">
                <FileText className="size-4 text-muted-foreground" aria-hidden />
                {t('knowledge.childPages')}
            </h3>
            <ul className="grid gap-3 sm:grid-cols-2">
                {childPages.map((child) => (
                    <li key={child.id}>
                        <Link
                            href={
                                child.projectId
                                    ? route('knowledge.show', { page: child.id, project: child.projectId })
                                    : route('knowledge.show', child.id)
                            }
                            className="block rounded-xl border bg-card p-4 transition-colors hover:border-primary/45"
                        >
                            <span className="block truncate font-medium">{child.title}</span>
                            <span className="mt-1 block text-xs text-muted-foreground">
                                {t('knowledge.lastUpdated')}
                                {formatRelativeDate(child.updatedAt)}
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </section>
    );
}
