import { buildTree, descendantIdsOf, type PageRef, type TreeNode } from '@/components/knowledge-sidebar';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useForm } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

type IndexExportDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    projectId: string;
    /** Pages of the scoped project — the sidebar filter already narrowed them. */
    pages: PageRef[];
};

/**
 * Cherry-picking dialog of the knowledge PDF export: the project's page
 * tree with one checkbox per page. Everything ships by default — the
 * dialog opens on the full document — and the rules of the hierarchy are
 * the document's own: a page never ships without its parent (picking a
 * sub-page completes its ancestor chain, without its siblings), and
 * unchecking a page drops its whole subtree. Disconnecting a sub-page
 * from a checked parent only subtracts from the snapshot.
 *
 * The request rides the same endpoint as the direct export, with the
 * selection under `pages` — the server re-freezes it in the document
 * order and re-validates the rules.
 */
export function IndexExportDialog({ open, onOpenChange, projectId, pages }: IndexExportDialogProps) {
    const { t } = useTranslation();
    const [selected, setSelected] = useState<Set<string>>(new Set());

    const exportForm = useForm<{ project: string; pages: string[] }>({ project: projectId, pages: [] });

    const allIds = useMemo(() => pages.map((page) => page.id), [pages]);
    const tree = useMemo(() => buildTree(pages), [pages]);
    const byId = useMemo(() => new Map(pages.map((page) => [page.id, page])), [pages]);

    // The dialog opens on the whole project: the selection resets on open
    // and on project change, so a reopened dialog never carries the
    // previous cherry-pick over.
    useEffect(() => {
        if (!open) {
            return;
        }

        setSelected(new Set(allIds));
        // eslint-disable-next-line react-hooks/exhaustive-deps -- useForm returns a stable instance.
    }, [open, projectId]);

    // The selection rides the form in the pages prop order — the backend
    // re-reads its own document order, the list only carries the pick.
    useEffect(() => {
        exportForm.setData('pages', allIds.filter((id) => selected.has(id)));
        // eslint-disable-next-line react-hooks/exhaustive-deps -- useForm returns a stable instance.
    }, [selected]);

    /**
     * The ancestor chain of a page, parent first — the pages a pick must
     * carry along, a sub-page never shipping without its parent. Guarded
     * against a corrupt cycle, like the tree walks around it.
     */
    const ancestorsOf = (pageId: string): string[] => {
        const chain: string[] = [];
        const seen = new Set<string>([pageId]);
        let parentId = byId.get(pageId)?.parentId ?? null;

        while (parentId !== null && !seen.has(parentId)) {
            const parent = byId.get(parentId);

            if (parent === undefined) {
                break;
            }

            chain.push(parent.id);
            seen.add(parent.id);
            parentId = parent.parentId;
        }

        return chain;
    };

    /**
     * One checkbox flip: checking a page ships its whole subtree and
     * completes its ancestor chain; unchecking it drops the whole subtree
     * — a sub-page never ships without its parent, so the subtree goes
     * with it.
     */
    const toggle = (pageId: string, checked: boolean): void => {
        setSelected((current) => {
            const next = new Set(current);

            if (checked) {
                next.add(pageId);
                descendantIdsOf(pages, pageId).forEach((id) => next.add(id));
                ancestorsOf(pageId).forEach((id) => next.add(id));
            } else {
                next.delete(pageId);
                descendantIdsOf(pages, pageId).forEach((id) => next.delete(id));
            }

            return next;
        });
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        exportForm.post(route('knowledge.export'), {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    const renderNode = (node: TreeNode, depth: number): React.ReactNode => (
        <div key={node.id}>
            <label
                className="flex cursor-pointer items-center gap-2 rounded-sm px-3 py-1.5 text-sm hover:bg-muted/50"
                style={{ paddingLeft: `${depth * 20 + 12}px` }}
                data-test="knowledge-export-page"
            >
                <Checkbox
                    id={`knowledge-export-page-${node.id}`}
                    data-test={`knowledge-export-page-${node.id}`}
                    checked={selected.has(node.id)}
                    onCheckedChange={(value) => toggle(node.id, value === true)}
                    aria-label={node.title}
                />
                <span className="truncate">{node.title}</span>
            </label>
            {node.children.map((child) => renderNode(child, depth + 1))}
        </div>
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md" data-test="knowledge-export-dialog">
                <DialogHeader>
                    <DialogTitle>{t('knowledge.export.dialogTitle')}</DialogTitle>
                    <DialogDescription>{t('knowledge.export.dialogDescription')}</DialogDescription>
                </DialogHeader>

                <form className="grid gap-3" onSubmit={submit}>
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-xs text-muted-foreground" data-test="knowledge-export-count">
                            {t('knowledge.export.selectedCount', { selected: selected.size, total: allIds.length })}
                        </span>
                        <span className="flex items-center gap-1">
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => setSelected(new Set(allIds))}
                                data-test="knowledge-export-select-all"
                            >
                                {t('knowledge.export.selectAll')}
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => setSelected(new Set())}
                                data-test="knowledge-export-deselect-all"
                            >
                                {t('knowledge.export.deselectAll')}
                            </Button>
                        </span>
                    </div>

                    {pages.length === 0 ? (
                        <p className="px-3 py-2.5 text-sm text-muted-foreground">
                            {t('knowledge.export.emptyPages')}
                        </p>
                    ) : (
                        <div className="max-h-72 overflow-y-auto rounded-md border py-1" data-test="knowledge-export-tree">
                            {tree.map((node) => renderNode(node, 0))}
                        </div>
                    )}

                    {exportForm.errors.pages ?? exportForm.errors.project ? (
                        <p role="alert" data-test="export-error" className="text-sm text-destructive">
                            {exportForm.errors.pages ?? exportForm.errors.project}
                        </p>
                    ) : null}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                            data-test="knowledge-export-cancel"
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={exportForm.processing || selected.size === 0}
                            data-test="knowledge-export-submit"
                        >
                            <Download aria-hidden />
                            {t('knowledge.export.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}