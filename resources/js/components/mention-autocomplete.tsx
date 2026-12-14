import * as React from "react";
import { useEffect, useRef, useState } from "react";
import { AtSign, BookOpen, Folder, Hash } from "lucide-react";
import { cn } from "@/lib/utils";
import {
    detectReferenceFragment,
    type ActiveReferenceFragment,
} from "@/lib/references";
import { Textarea } from "@/components/ui/textarea";
import {
    useReferenceSearch,
    type ReferenceOption,
} from "@/hooks/use-reference-search";

type MentionAutocompleteProps = Omit<
    React.ComponentProps<"textarea">,
    "value" | "onChange"
> & {
    value: string;
    onChange: (value: string) => void;
};

const OPTION_ICONS: Record<ReferenceOption["refType"], typeof AtSign> = {
    user: AtSign,
    project: Folder,
    issue: Hash,
    knowledge: BookOpen,
};

/**
 * Comment textarea with the inline reference autocomplete: typing "@"
 * lists the mentionable members and projects (shared `mentionables` prop,
 * filtered on the fly), "#" lists the workspace issues and "_" the
 * knowledge pages (both served by the debounced search hook). Clicking an
 * option — or pressing Enter / Tab — replaces the current fragment with
 * the taskr:// reference markdown followed by a space, compatible with
 * the markdown storage (no ProseMirror node involved).
 */
export function MentionAutocomplete({
    value,
    onChange,
    ...textareaProps
}: MentionAutocompleteProps) {
    const textareaRef = useRef<HTMLTextAreaElement | null>(null);
    // Suppresses the caret re-detection right after an insertion, until
    // the caret is restored to its post-insertion position.
    const suppressDetect = useRef(false);
    const [fragment, setFragment] = useState<ActiveReferenceFragment | null>(
        null,
    );
    const [activeIndex, setActiveIndex] = useState(0);

    const { options } = useReferenceSearch({
        trigger: fragment?.trigger ?? null,
        query: fragment?.query ?? "",
    });

    // The option list can shrink under the cursor (a refined query brings
    // fewer results back): reset the highlight whenever the fragment
    // changes, and clamp before inserting, so Enter / Tab never
    // dereference a vanished option.
    useEffect(() => {
        setActiveIndex(0);
    }, [fragment?.trigger, fragment?.query]);

    const detect = () => {
        if (suppressDetect.current) {
            return;
        }

        const textarea = textareaRef.current;

        if (textarea === null) {
            return;
        }

        const next = detectReferenceFragment(
            textarea.value,
            textarea.selectionStart ?? textarea.value.length,
        );

        setFragment(next);

        if (next === null) {
            setActiveIndex(0);
        }
    };

    const handleChange = (
        event: React.ChangeEvent<HTMLTextAreaElement>,
    ) => {
        onChange(event.target.value);

        const next = detectReferenceFragment(
            event.target.value,
            event.target.selectionStart ?? event.target.value.length,
        );

        setFragment(next);

        if (next === null) {
            setActiveIndex(0);
        }
    };

    const insert = (option: ReferenceOption) => {
        const textarea = textareaRef.current;

        if (textarea === null || fragment === null) {
            return;
        }

        const caret = textarea.selectionStart ?? value.length;
        const markdown = `${option.markdown} `;
        const nextValue = `${value.slice(0, fragment.start)}${markdown}${value.slice(caret)}`;
        const nextCaret = fragment.start + markdown.length;

        suppressDetect.current = true;
        onChange(nextValue);
        setFragment(null);
        setActiveIndex(0);

        requestAnimationFrame(() => {
            textarea.focus();
            textarea.setSelectionRange(nextCaret, nextCaret);
            suppressDetect.current = false;
        });
    };

    const handleKeyDown = (
        event: React.KeyboardEvent<HTMLTextAreaElement>,
    ) => {
        if (fragment === null || options.length === 0) {
            return;
        }

        if (event.key === "ArrowDown") {
            event.preventDefault();
            setActiveIndex((index) => (index + 1) % options.length);
        } else if (event.key === "ArrowUp") {
            event.preventDefault();
            setActiveIndex(
                (index) => (index - 1 + options.length) % options.length,
            );
        } else if (event.key === "Enter" || event.key === "Tab") {
            event.preventDefault();
            const selected = options[Math.min(activeIndex, options.length - 1)];
            if (selected) {
                insert(selected);
            }
        } else if (event.key === "Escape") {
            event.preventDefault();
            event.stopPropagation();
            event.nativeEvent.stopPropagation();
            setFragment(null);
        }
    };

    return (
        <div className="relative">
            <Textarea
                {...textareaProps}
                ref={textareaRef}
                value={value}
                onChange={handleChange}
                onKeyDown={handleKeyDown}
                onClick={detect}
                onKeyUp={detect}
            />
            {fragment !== null && options.length > 0 ? (
                <div
                    data-test="mention-autocomplete"
                    role="listbox"
                    className="absolute inset-x-0 top-full z-30 mt-1 overflow-hidden rounded-lg border bg-popover p-1 text-popover-foreground shadow-lg"
                >
                    {options.map((option, index) => {
                        const Icon = OPTION_ICONS[option.refType];
                        const isHandle = option.refType === "user" || option.refType === "project";

                        return (
                            <button
                                key={`${option.refType}-${option.refId}`}
                                type="button"
                                role="option"
                                aria-selected={index === activeIndex}
                                data-test="mention-option"
                                data-ref-type={option.refType}
                                data-ref-id={option.refId}
                                {...(isHandle ? { "data-handle": option.refId } : {})}
                                onMouseDown={(event) => {
                                    event.preventDefault();
                                    insert(option);
                                }}
                                className={cn(
                                    "flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-accent",
                                    index === activeIndex && "bg-accent",
                                )}
                            >
                                <Icon
                                    className="size-3.5 shrink-0 text-muted-foreground"
                                    aria-hidden
                                />
                                <span className="font-mono text-xs">
                                    {option.label}
                                </span>
                                <span className="truncate text-xs text-muted-foreground">
                                    {option.sublabel}
                                </span>
                            </button>
                        );
                    })}
                </div>
            ) : null}
        </div>
    );
}
