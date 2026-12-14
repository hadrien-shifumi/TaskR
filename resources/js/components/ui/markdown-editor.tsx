import * as React from "react"
import { useCallback, useEffect, useMemo, useRef, useState } from "react"
import {
  EditorContent,
  useEditor,
  useEditorState,
  type Editor,
  type Extensions,
} from "@tiptap/react"
import type { EditorView } from "@tiptap/pm/view"
import { StarterKit } from "@tiptap/starter-kit"
import { TaskItem, TaskList } from "@tiptap/extension-list"
import { TableKit } from "@tiptap/extension-table"
import { Placeholder } from "@tiptap/extensions"
import { Markdown, type MarkdownStorage } from "tiptap-markdown"
import {
  AtSign,
  BoldIcon,
  BookOpen,
  CodeIcon,
  CodeXmlIcon,
  Folder,
  Hash,
  Heading1Icon,
  Heading2Icon,
  Heading3Icon,
  ItalicIcon,
  Link2OffIcon,
  LinkIcon,
  ListIcon,
  ListOrderedIcon,
  ListTodoIcon,
  MinusIcon,
  QuoteIcon,
  Redo2Icon,
  StrikethroughIcon,
  TableIcon,
  UnderlineIcon,
  Undo2Icon,
} from "lucide-react"
import { cn } from "cn"

import { Button } from "@/components/ui/button"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"
import { Input } from "@/components/ui/input"
import { markdownProse } from "@/components/ui/markdown-view"
import {
  ReferenceAutocomplete,
  TaskrReference,
  type EditorReferenceMatch,
  type ReferenceAutocompleteController,
} from "@/components/ui/taskr-reference-extension"
import {
  useReferenceSearch,
  type ReferenceOption,
  type ReferenceTrigger,
} from "@/hooks/use-reference-search"

const OPTION_ICONS: Record<ReferenceOption["refType"], typeof AtSign> = {
  user: AtSign,
  project: Folder,
  issue: Hash,
  knowledge: BookOpen,
}

type PopoverPosition = {
  left: number
  top?: number
  bottom?: number
  /** Height ceiling on the chosen side: the list scrolls past it. */
  maxHeight: number
}

const POPOVER_WIDTH_PX = 288
/** Tallest the list ever grows — the `max-h-60` ceiling on its class. */
const POPOVER_MAX_HEIGHT_PX = 240
/** Floor when both sides are tight: about two rows stay readable. */
const POPOVER_MIN_HEIGHT_PX = 72
/** Breathing room kept between the list, the caret and the container edge. */
const POPOVER_GAP_PX = 8

const DEFAULT_POPOVER_POSITION: PopoverPosition = {
  left: 12,
  top: 44,
  maxHeight: POPOVER_MAX_HEIGHT_PX,
}

/**
 * The nearest ancestor that clips its overflow — the scrollable body of a
 * dialog, a scrolling page — whose visible box the list has to stay
 * inside. Null when nothing clips before the viewport.
 */
function findClippingContainer(element: HTMLElement): HTMLElement | null {
  for (
    let current = element.parentElement;
    current !== null;
    current = current.parentElement
  ) {
    const { overflowY } = getComputedStyle(current)

    if (
      overflowY === "auto" ||
      overflowY === "scroll" ||
      overflowY === "hidden" ||
      overflowY === "clip"
    ) {
      return current
    }
  }

  return null
}

function createEditorExtensions(
  controllerRef: React.MutableRefObject<ReferenceAutocompleteController | null>,
): Extensions {
  return [
    StarterKit.configure({
      link: { openOnClick: false },
    }),
    TaskList,
    TaskItem.configure({ nested: true }),
    TableKit,
    Placeholder.configure({ placeholder: "Write in markdown…" }),
    TaskrReference,
    ReferenceAutocomplete.configure({ controllerRef }),
    Markdown.configure({
      html: false,
      linkify: true,
      transformPastedText: true,
      transformCopiedText: true,
    }),
  ]
}

function toMarkdown(editor: Editor): string {
  const storage = editor.storage as unknown as { markdown: MarkdownStorage }
  return storage.markdown.getMarkdown()
}

/**
 * Mounts a Tiptap document fed from a markdown string and kept in sync with it.
 * Pass `onChange` for an editable editor that reports markdown back.
 */
function useMarkdownDocument(
  value: string,
  extensions: Extensions,
  onChange?: (markdown: string) => void,
) {
  const onChangeRef = useRef(onChange)
  onChangeRef.current = onChange

  const editor = useEditor({
    extensions,
    content: value,
    editable: onChange !== undefined,
    onUpdate: onChange
      ? ({ editor }) => onChangeRef.current?.(toMarkdown(editor))
      : undefined,
  })

  useEffect(() => {
    if (!editor || editor.isDestroyed) {
      return
    }
    if (value !== toMarkdown(editor)) {
      editor.commands.setContent(value, { emitUpdate: false })
    }
  }, [editor, value])

  return editor
}

function ToolbarButton({
  label,
  active = false,
  ...props
}: React.ComponentProps<typeof Button> & { label: string; active?: boolean }) {
  return (
    <Button
      variant="ghost"
      size="icon-sm"
      title={label}
      aria-label={label}
      aria-pressed={active}
      className={cn("text-muted-foreground", active && "bg-muted text-foreground")}
      {...props}
    />
  )
}

function Toolbar({ editor }: { editor: Editor }) {
  const [linkUrl, setLinkUrl] = useState("")
  const [showLinkInput, setShowLinkInput] = useState(false)

  const state = useEditorState({
    editor,
    selector: ({ editor }) => ({
      canUndo: editor.can().undo(),
      canRedo: editor.can().redo(),
      heading1: editor.isActive("heading", { level: 1 }),
      heading2: editor.isActive("heading", { level: 2 }),
      heading3: editor.isActive("heading", { level: 3 }),
      bold: editor.isActive("bold"),
      italic: editor.isActive("italic"),
      underline: editor.isActive("underline"),
      strike: editor.isActive("strike"),
      code: editor.isActive("code"),
      bulletList: editor.isActive("bulletList"),
      orderedList: editor.isActive("orderedList"),
      taskList: editor.isActive("taskList"),
      blockquote: editor.isActive("blockquote"),
      codeBlock: editor.isActive("codeBlock"),
      link: editor.isActive("link"),
    }),
  })

  const chain = () => editor.chain().focus()

  const openLinkInput = () => {
    setLinkUrl((editor.getAttributes("link").href as string | undefined) ?? "")
    setShowLinkInput(true)
  }

  const applyLink = (event: React.FormEvent) => {
    event.preventDefault()
    const href = linkUrl.trim()
    if (href) {
      chain().extendMarkRange("link").setLink({ href }).run()
    } else {
      chain().extendMarkRange("link").unsetLink().run()
    }
    setShowLinkInput(false)
    setLinkUrl("")
  }

  return (
    <>
      <div className="flex flex-wrap items-center gap-0.5 border-b bg-muted/40 px-1 py-1">
        <ToolbarButton label="Undo" disabled={!state.canUndo} onClick={() => chain().undo().run()}>
          <Undo2Icon />
        </ToolbarButton>
        <ToolbarButton label="Redo" disabled={!state.canRedo} onClick={() => chain().redo().run()}>
          <Redo2Icon />
        </ToolbarButton>
        <div className="mx-1 h-4 w-px shrink-0 bg-border" />
        <ToolbarButton label="Heading 1" active={state.heading1} onClick={() => chain().toggleHeading({ level: 1 }).run()}>
          <Heading1Icon />
        </ToolbarButton>
        <ToolbarButton label="Heading 2" active={state.heading2} onClick={() => chain().toggleHeading({ level: 2 }).run()}>
          <Heading2Icon />
        </ToolbarButton>
        <ToolbarButton label="Heading 3" active={state.heading3} onClick={() => chain().toggleHeading({ level: 3 }).run()}>
          <Heading3Icon />
        </ToolbarButton>
        <div className="mx-1 h-4 w-px shrink-0 bg-border" />
        <ToolbarButton label="Bold" active={state.bold} onClick={() => chain().toggleBold().run()}>
          <BoldIcon />
        </ToolbarButton>
        <ToolbarButton label="Italic" active={state.italic} onClick={() => chain().toggleItalic().run()}>
          <ItalicIcon />
        </ToolbarButton>
        <ToolbarButton label="Underline" active={state.underline} onClick={() => chain().toggleUnderline().run()}>
          <UnderlineIcon />
        </ToolbarButton>
        <ToolbarButton label="Strikethrough" active={state.strike} onClick={() => chain().toggleStrike().run()}>
          <StrikethroughIcon />
        </ToolbarButton>
        <ToolbarButton label="Inline code" active={state.code} onClick={() => chain().toggleCode().run()}>
          <CodeIcon />
        </ToolbarButton>
        <div className="mx-1 h-4 w-px shrink-0 bg-border" />
        <ToolbarButton label="Bullet list" active={state.bulletList} onClick={() => chain().toggleBulletList().run()}>
          <ListIcon />
        </ToolbarButton>
        <ToolbarButton label="Numbered list" active={state.orderedList} onClick={() => chain().toggleOrderedList().run()}>
          <ListOrderedIcon />
        </ToolbarButton>
        <ToolbarButton label="Task list" active={state.taskList} onClick={() => chain().toggleTaskList().run()}>
          <ListTodoIcon />
        </ToolbarButton>
        <div className="mx-1 h-4 w-px shrink-0 bg-border" />
        <ToolbarButton label="Quote" active={state.blockquote} onClick={() => chain().toggleBlockquote().run()}>
          <QuoteIcon />
        </ToolbarButton>
        <ToolbarButton label="Code block" active={state.codeBlock} onClick={() => chain().toggleCodeBlock().run()}>
          <CodeXmlIcon />
        </ToolbarButton>
        <ToolbarButton label="Divider" onClick={() => chain().setHorizontalRule().run()}>
          <MinusIcon />
        </ToolbarButton>
        <div className="mx-1 h-4 w-px shrink-0 bg-border" />
        <ToolbarButton label="Link" active={state.link} onClick={openLinkInput}>
          <LinkIcon />
        </ToolbarButton>
        <ToolbarButton label="Remove link" disabled={!state.link} onClick={() => chain().unsetLink().run()}>
          <Link2OffIcon />
        </ToolbarButton>
        <DropdownMenu>
          <DropdownMenuTrigger
            render={
              <Button
                variant="ghost"
                size="icon-sm"
                title="Table"
                aria-label="Table"
                aria-haspopup="menu"
                className="text-muted-foreground"
              />
            }
          >
            <TableIcon />
          </DropdownMenuTrigger>
          <DropdownMenuContent align="start">
            <DropdownMenuItem onClick={() => chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()}>
              Insert table
            </DropdownMenuItem>
            <DropdownMenuItem onClick={() => chain().addRowAfter().run()}>Add row</DropdownMenuItem>
            <DropdownMenuItem onClick={() => chain().addColumnAfter().run()}>Add column</DropdownMenuItem>
            <DropdownMenuItem onClick={() => chain().deleteRow().run()}>Delete row</DropdownMenuItem>
            <DropdownMenuItem onClick={() => chain().deleteColumn().run()}>Delete column</DropdownMenuItem>
            <DropdownMenuItem variant="destructive" onClick={() => chain().deleteTable().run()}>
              Delete table
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      </div>
      {showLinkInput ? (
        <form className="flex items-center gap-2 border-b bg-muted/20 px-2 py-1.5" onSubmit={applyLink}>
          <Input
            type="url"
            value={linkUrl}
            onChange={(event) => setLinkUrl(event.target.value)}
            placeholder="https://example.com"
            autoFocus
            onKeyDown={(event) => {
              if (event.key === "Escape") {
                setShowLinkInput(false)
              }
            }}
            className="h-7"
          />
          <Button type="submit" size="sm">
            Apply
          </Button>
          <Button type="button" variant="ghost" size="sm" onClick={() => setShowLinkInput(false)}>
            Cancel
          </Button>
        </form>
      ) : null}
    </>
  )
}

/**
 * Full markdown WYSIWYG editor. The value is a plain markdown string.
 *
 * With `fill`, the editor stretches to its container height (the parent must
 * give it a bounded height) and its own writing area scrolls, instead of the
 * fixed `min-h-48` block.
 */
function MarkdownEditor({
  value,
  onChange,
  className,
  fill = false,
}: {
  value: string
  onChange: (markdown: string) => void
  className?: string
  fill?: boolean
}) {
  const wrapperRef = useRef<HTMLDivElement | null>(null)
  const controllerRef = useRef<ReferenceAutocompleteController | null>(null)
  const extensions = useMemo(() => createEditorExtensions(controllerRef), [])
  const editor = useMarkdownDocument(value, extensions, onChange)

  const [match, setMatch] = useState<EditorReferenceMatch | null>(null)
  const [dismissed, setDismissed] = useState<{
    from: number
    trigger: ReferenceTrigger
  } | null>(null)
  const [activeIndex, setActiveIndex] = useState(0)
  const [position, setPosition] = useState<PopoverPosition>(
    DEFAULT_POPOVER_POSITION,
  )

  const matchRef = useRef<EditorReferenceMatch | null>(null)
  const dismissedRef = useRef<{ from: number; trigger: ReferenceTrigger } | null>(null)
  const activeIndexRef = useRef(0)

  const isDismissed =
    match !== null &&
    dismissed !== null &&
    dismissed.from === match.from &&
    dismissed.trigger === match.trigger
  const activeMatch = isDismissed ? null : match

  const { options } = useReferenceSearch({
    trigger: activeMatch?.trigger ?? null,
    query: activeMatch?.query ?? "",
  })

  const isOpen = activeMatch !== null && options.length > 0
  const isOpenRef = useRef(isOpen)
  isOpenRef.current = isOpen
  const optionsRef = useRef(options)
  optionsRef.current = options
  const activeMatchRef = useRef(activeMatch)
  activeMatchRef.current = activeMatch

  useEffect(() => {
    activeIndexRef.current = 0
    setActiveIndex(0)
  }, [activeMatch?.trigger, activeMatch?.query])

  // A capped list scrolls on its own: the highlighted row follows the
  // arrow keys, and a refined query brings the top of the list back.
  const activeOptionRef = useRef<HTMLButtonElement | null>(null)

  useEffect(() => {
    if (isOpen) {
      activeOptionRef.current?.scrollIntoView({ block: "nearest" })
    }
  }, [isOpen, activeIndex, options.length])

  const updatePopoverPosition = useCallback(
    (view: EditorView, currentMatch: EditorReferenceMatch) => {
      const wrapper = wrapperRef.current
      if (!wrapper) {
        return
      }

      try {
        const wrapperRect = wrapper.getBoundingClientRect()
        const coords = view.coordsAtPos(currentMatch.from)
        const maxWidth = Math.min(
          POPOVER_WIDTH_PX,
          Math.max(180, wrapperRect.width - 16),
        )
        const left = Math.max(
          8,
          Math.min(
            coords.left - wrapperRect.left,
            Math.max(8, wrapperRect.width - maxWidth - 8),
          ),
        )
        // Room on each side of the caret, inside the visible box of the
        // nearest clipping ancestor (the scrollable body of a dialog, the
        // viewport on a page): the list never hides under an edge.
        const bounds = findClippingContainer(wrapper)?.getBoundingClientRect()
        const spaceAbove =
          coords.top - Math.max(bounds?.top ?? 0, 0) - POPOVER_GAP_PX
        const spaceBelow =
          Math.min(bounds?.bottom ?? window.innerHeight, window.innerHeight) -
          coords.bottom -
          POPOVER_GAP_PX
        // The full list goes below when it fits there, above when it only
        // fits above, otherwise on the roomier side — capped to that room.
        const openAbove =
          spaceBelow < POPOVER_MAX_HEIGHT_PX &&
          (spaceAbove >= POPOVER_MAX_HEIGHT_PX || spaceAbove > spaceBelow)
        const maxHeight = Math.max(
          POPOVER_MIN_HEIGHT_PX,
          Math.min(POPOVER_MAX_HEIGHT_PX, openAbove ? spaceAbove : spaceBelow),
        )
        const nextPos: PopoverPosition = openAbove
          ? {
              left,
              bottom: Math.max(8, wrapperRect.bottom - coords.top + POPOVER_GAP_PX / 2),
              maxHeight,
            }
          : {
              left,
              top: Math.max(8, coords.bottom - wrapperRect.top + POPOVER_GAP_PX / 2),
              maxHeight,
            }

        setPosition((prev) =>
          prev.left === nextPos.left &&
          prev.top === nextPos.top &&
          prev.bottom === nextPos.bottom &&
          prev.maxHeight === nextPos.maxHeight
            ? prev
            : nextPos,
        )
      } catch {
        setPosition(DEFAULT_POPOVER_POSITION)
      }
    },
    [],
  )

  const insertOption = useCallback(
    (option: ReferenceOption) => {
      const currentMatch = activeMatchRef.current
      if (!editor || editor.isDestroyed || currentMatch === null) {
        return
      }

      matchRef.current = null
      dismissedRef.current = null
      isOpenRef.current = false
      activeIndexRef.current = 0
      setMatch(null)
      setDismissed(null)
      setActiveIndex(0)

      editor
        .chain()
        .focus()
        .insertContentAt(
          { from: currentMatch.from, to: currentMatch.to },
          [
            {
              type: "taskrReference",
              attrs: {
                refType: option.refType,
                refId: option.refId,
                label: option.insertLabel,
              },
            },
            { type: "text", text: " " },
          ],
        )
        .run()
    },
    [editor],
  )

  const dismissPopover = useCallback(() => {
    const currentMatch = activeMatchRef.current
    if (currentMatch === null) {
      return
    }
    const nextDismissed = {
      from: currentMatch.from,
      trigger: currentMatch.trigger,
    }
    dismissedRef.current = nextDismissed
    isOpenRef.current = false
    setDismissed(nextDismissed)
  }, [])

  controllerRef.current = {
    onMatchChange(nextMatch, view) {
      const prev = matchRef.current
      const same =
        prev === nextMatch ||
        (prev !== null &&
          nextMatch !== null &&
          prev.from === nextMatch.from &&
          prev.to === nextMatch.to &&
          prev.trigger === nextMatch.trigger &&
          prev.query === nextMatch.query)

      if (
        dismissedRef.current !== null &&
        (nextMatch === null ||
          nextMatch.from !== dismissedRef.current.from ||
          nextMatch.trigger !== dismissedRef.current.trigger)
      ) {
        dismissedRef.current = null
        setDismissed(null)
      }

      if (!same) {
        matchRef.current = nextMatch
        setMatch(nextMatch)
      }

      if (nextMatch !== null) {
        updatePopoverPosition(view, nextMatch)
      }
    },
    onKeyDown(event) {
      if (!isOpenRef.current || optionsRef.current.length === 0) {
        return false
      }

      const currentOptions = optionsRef.current
      if (event.key === "ArrowDown") {
        event.preventDefault()
        const nextIndex = (activeIndexRef.current + 1) % currentOptions.length
        activeIndexRef.current = nextIndex
        setActiveIndex(nextIndex)
        return true
      }

      if (event.key === "ArrowUp") {
        event.preventDefault()
        const nextIndex =
          (activeIndexRef.current - 1 + currentOptions.length) %
          currentOptions.length
        activeIndexRef.current = nextIndex
        setActiveIndex(nextIndex)
        return true
      }

      if (event.key === "Enter" || event.key === "Tab") {
        event.preventDefault()
        const selected =
          currentOptions[Math.min(activeIndexRef.current, currentOptions.length - 1)]
        if (selected) {
          insertOption(selected)
        }
        return true
      }

      if (event.key === "Escape") {
        event.preventDefault()
        event.stopPropagation()
        dismissPopover()
        return true
      }

      return false
    },
    onBlur() {
      if (matchRef.current !== null) {
        matchRef.current = null
        isOpenRef.current = false
        setMatch(null)
      }
    },
  }

  return (
    <div
      ref={wrapperRef}
      data-slot="markdown-editor"
      className={cn(
        "relative rounded-lg border border-input focus-within:border-ring focus-within:ring-3 focus-within:ring-ring/50 dark:bg-input/30",
        fill && "flex min-h-0 flex-1 flex-col",
        className
      )}
    >
      {editor ? (
        <Toolbar editor={editor} />
      ) : (
        <div className="h-[36px] border-b bg-muted/40" aria-hidden="true" />
      )}
      {isOpen ? (
        <div
          data-test="mention-autocomplete"
          role="listbox"
          style={{
            left: `${position.left}px`,
            maxHeight: `${position.maxHeight}px`,
            ...(position.top !== undefined ? { top: `${position.top}px` } : {}),
            ...(position.bottom !== undefined
              ? { bottom: `${position.bottom}px` }
              : {}),
          }}
          onKeyDown={(event) => {
            if (event.key === "Escape") {
              event.preventDefault()
              event.stopPropagation()
              event.nativeEvent.stopPropagation()
              dismissPopover()
            }
          }}
          className="absolute z-50 max-h-60 w-72 max-w-[calc(100%-1rem)] overflow-y-auto rounded-lg border bg-popover p-1 text-popover-foreground shadow-lg"
        >
          {options.map((option, index) => {
            const Icon = OPTION_ICONS[option.refType]
            const isHandle =
              option.refType === "user" || option.refType === "project"

            return (
              <button
                key={`${option.refType}-${option.refId}`}
                ref={index === activeIndex ? activeOptionRef : undefined}
                type="button"
                role="option"
                aria-selected={index === activeIndex}
                data-test="mention-option"
                data-ref-type={option.refType}
                data-ref-id={option.refId}
                {...(isHandle ? { "data-handle": option.refId } : {})}
                onMouseDown={(event) => {
                  event.preventDefault()
                  insertOption(option)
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
                <span className="font-mono text-xs">{option.label}</span>
                {option.sublabel ? (
                  <span className="truncate text-xs text-muted-foreground">
                    {option.sublabel}
                  </span>
                ) : null}
              </button>
            )
          })}
        </div>
      ) : null}
      <EditorContent
        editor={editor}
        onScroll={() => {
          if (editor && !editor.isDestroyed && activeMatchRef.current !== null) {
            updatePopoverPosition(editor.view, activeMatchRef.current)
          }
        }}
        className={cn(
          "px-3 py-2 text-sm",
          fill && "min-h-0 flex-1 overflow-y-auto",
          fill
            ? "[&_.ProseMirror]:min-h-full [&_.ProseMirror]:outline-none"
            : "[&_.ProseMirror]:min-h-48 [&_.ProseMirror]:outline-none",
          "[&_.is-empty:first-child::before]:content-(attr(data-placeholder)) [&_.is-empty:first-child::before]:float-left [&_.is-empty:first-child::before]:h-0 [&_.is-empty:first-child::before]:pointer-events-none [&_.is-empty:first-child::before]:text-muted-foreground",
          markdownProse
        )}
      />
    </div>
  )
}

export { MarkdownEditor }
