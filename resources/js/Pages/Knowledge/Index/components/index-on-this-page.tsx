import { ChevronDown, ListTree } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { MarkdownHeading } from '@/components/ui/markdown-view';

/** "On this page" TOC: a sticky right rail on xl+, a collapsible block above the article below. */
export function OnThisPage({
    headings,
    variant,
}: {
    headings: MarkdownHeading[];
    variant: 'mobile' | 'desktop';
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const reactId = useId();
    const listId = `knowledge-toc-list-${variant}-${reactId.replace(/[^a-zA-Z0-9-]/g, '')}`;

    if (headings.length === 0) {
        return null;
    }

    if (variant === 'desktop') {
        return (
            <nav
                aria-label={t('knowledge.onThisPage')}
                className="hidden xl:block xl:sticky xl:top-[calc(80px+env(safe-area-inset-top))]"
            >
                <p className="mb-2 flex items-center gap-2 font-mono text-[12px] tracking-[0.08em] text-muted-foreground uppercase">
                    <ListTree className="size-3.5 shrink-0" aria-hidden />
                    {t('knowledge.onThisPage')}
                </p>
                <ul className="space-y-1 border-l pl-4">
                    {headings.map((heading) => (
                        <li key={heading.id}>
                            <a
                                href={`#${heading.id}`}
                                onClick={(event) => {
                                    event.preventDefault();
                                    document
                                        .getElementById(heading.id)
                                        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                                }}
                                className={`block truncate py-1 text-sm text-muted-foreground transition-colors hover:text-foreground ${
                                    heading.level === 1 ? '' : heading.level === 2 ? 'pl-3' : 'pl-6'
                                }`}
                            >
                                {heading.text}
                            </a>
                        </li>
                    ))}
                </ul>
            </nav>
        );
    }

    return (
        <nav aria-label={t('knowledge.onThisPage')} className="mb-4 xl:hidden">
            <button
                type="button"
                onClick={() => setOpen((previous) => !previous)}
                aria-expanded={open}
                aria-controls={open ? listId : undefined}
                className="flex w-full items-center justify-between rounded-xl border bg-card px-4 py-3 text-sm font-medium"
            >
                <span className="flex items-center gap-2">
                    <ListTree className="size-4 text-muted-foreground" aria-hidden />
                    {t('knowledge.onThisPage')}
                </span>
                <ChevronDown
                    className={`size-4 text-muted-foreground transition-transform ${open ? 'rotate-180' : ''}`}
                    aria-hidden
                />
            </button>
            {open ? (
                <ul id={listId} className="mt-2 space-y-1 border-l pl-4">
                    {headings.map((heading) => (
                        <li key={heading.id}>
                            <a
                                href={`#${heading.id}`}
                                onClick={(event) => {
                                    event.preventDefault();
                                    document
                                        .getElementById(heading.id)
                                        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                                }}
                                className={`block truncate py-1 text-sm text-muted-foreground transition-colors hover:text-foreground ${
                                    heading.level === 1 ? '' : heading.level === 2 ? 'pl-3' : 'pl-6'
                                }`}
                            >
                                {heading.text}
                            </a>
                        </li>
                    ))}
                </ul>
            ) : null}
        </nav>
    );
}
