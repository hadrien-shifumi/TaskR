import { useEffect, useRef, useState } from "react";
import { usePage } from "@inertiajs/react";
import {
    filterMentionables,
    formatReferenceMarkdown,
    type ReferenceTrigger,
} from "@/lib/references";
import type { PageSharedProps } from "@/types";

export type { ReferenceTrigger };

/** One pickable suggestion, ready to render and ready to insert. */
export type ReferenceOption = {
    refType: "user" | "project" | "issue" | "knowledge";
    refId: string;
    /** Displayed label in the dropdown list: `@handle`, `#Titre`, `_Titre`. */
    label: string;
    /** Prefixed label inserted into markdown and editor chips: `@Nom`, `#Titre`, `_Titre`. */
    insertLabel: string;
    /** Muted context: the member/project name, the issue's project, the page's path. */
    sublabel: string | null;
    /**
     * The markdown written on pick: `formatReferenceMarkdown` without the
     * trailing space — the caller adds it, so the caret math stays theirs.
     */
    markdown: string;
};

type IssueSearchRow = {
    id: string;
    title: string;
    projectId: string;
    projectName: string | null;
};

type KnowledgeSearchRow = {
    id: string;
    title: string;
    projectId: string | null;
    projectName: string | null;
    path: string[];
};

/** The autocomplete renders 8 rows, the same size filterMentionables truncates to. */
const SEARCH_LIMIT = 8;

/** Small debounce so fast typing never hammers the search endpoints. */
const SEARCH_DEBOUNCE_MS = 150;

function issueOption(row: IssueSearchRow): ReferenceOption {
    const insertLabel = `#${row.title}`;

    return {
        refType: "issue",
        refId: row.id,
        label: insertLabel,
        insertLabel,
        sublabel: row.projectName,
        markdown: formatReferenceMarkdown("issue", row.id, insertLabel),
    };
}

function knowledgeOption(row: KnowledgeSearchRow): ReferenceOption {
    const insertLabel = `_${row.title}`;

    return {
        refType: "knowledge",
        refId: row.id,
        label: insertLabel,
        insertLabel,
        sublabel: row.path.length > 0 ? row.path.join(" › ") : row.projectName,
        markdown: formatReferenceMarkdown("knowledge", row.id, insertLabel),
    };
}

/**
 * The suggestions behind the inline reference autocomplete, shaped for both
 * rendering and insertion. `@` filters the shared `mentionables` prop
 * synchronously (the list already travelled with the page); `#` and `_`
 * query the server after a short debounce, on an empty query too (the
 * endpoints answer with the most recent rows). A stale answer never
 * overwrites a newer one — every keystroke bumps a request id the handlers
 * re-check before applying — and a network error degrades to an empty list,
 * never to an exception.
 */
export function useReferenceSearch({
    trigger,
    query,
}: {
    trigger: ReferenceTrigger | null;
    query: string;
}): { options: ReferenceOption[]; searching: boolean } {
    const { mentionables } = usePage<PageSharedProps>().props;
    const [options, setOptions] = useState<ReferenceOption[]>([]);
    const [searching, setSearching] = useState(false);
    const latestRequest = useRef(0);
    const controllerRef = useRef<AbortController | null>(null);

    useEffect(() => {
        const requestId = ++latestRequest.current;
        controllerRef.current?.abort();

        if (trigger === null) {
            setOptions([]);
            setSearching(false);

            return;
        }

        if (trigger === "@") {
            setOptions(
                filterMentionables(mentionables ?? [], query).map(
                    (mentionable): ReferenceOption => {
                        // A mentionable with no name falls back to its
                        // handle so the inserted label is never empty.
                        const displayName = mentionable.name || mentionable.handle;
                        const insertLabel = `@${displayName}`;

                        return {
                            refType: mentionable.type,
                            refId: mentionable.handle,
                            label: `@${mentionable.handle}`,
                            insertLabel,
                            sublabel: displayName,
                            markdown: formatReferenceMarkdown(
                                mentionable.type,
                                mentionable.handle,
                                insertLabel,
                            ),
                        };
                    },
                ),
            );
            setSearching(false);

            return;
        }

        const controller = new AbortController();
        controllerRef.current = controller;
        setSearching(true);

        const timer = setTimeout(() => {
            const url =
                trigger === "#"
                    ? route("issues.search", { q: query, limit: SEARCH_LIMIT })
                    : route("knowledge.references", {
                          q: query,
                          limit: SEARCH_LIMIT,
                      });

            fetch(url, {
                headers: { Accept: "application/json" },
                signal: controller.signal,
            })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error(`Search failed: ${response.status}`);
                    }

                    return response.json();
                })
                .then((rows: IssueSearchRow[] | KnowledgeSearchRow[]) => {
                    if (latestRequest.current !== requestId) {
                        return;
                    }
                    setOptions(
                        trigger === "#"
                            ? (rows as IssueSearchRow[]).map(issueOption)
                            : (rows as KnowledgeSearchRow[]).map(knowledgeOption),
                    );
                    setSearching(false);
                })
                .catch(() => {
                    if (latestRequest.current !== requestId) {
                        return;
                    }
                    // Aborted requests and network failures both land here:
                    // an empty list hides the popover, nothing throws.
                    setOptions([]);
                    setSearching(false);
                });
        }, SEARCH_DEBOUNCE_MS);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [trigger, query, mentionables]);

    return { options, searching };
}
