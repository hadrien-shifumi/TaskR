import type { MutableRefObject } from "react"
import { Extension, Node } from "@tiptap/core"
import { Plugin, PluginKey, type EditorState } from "@tiptap/pm/state"
import type { EditorView } from "@tiptap/pm/view"
import {
  detectReferenceFragment,
  formatReferenceMarkdown,
  parseTaskrUri,
  unescapeReferenceLabel,
  type ReferenceTrigger,
  type TaskrReferenceType,
} from "@/lib/references"

type MarkdownSerializerStateLike = {
  text: (text: string, escape?: boolean) => void
}

type MarkdownItToken = {
  meta?: {
    refType: TaskrReferenceType
    refId: string
    label: string
  }
}

type MarkdownItInlineState = {
  src: string
  pos: number
  posMax: number
  push: (type: string, tag: string, nesting: number) => MarkdownItToken
}

type MarkdownItInstance = {
  inline: {
    ruler: {
      before: (
        beforeName: string,
        ruleName: string,
        fn: (state: MarkdownItInlineState, silent: boolean) => boolean,
      ) => void
    }
  }
  renderer: {
    rules: Record<string, (tokens: MarkdownItToken[], idx: number) => string>
  }
}

/** Tracks markdown-it instances already patched so `parse.setup` stays idempotent. */
const patchedMarkdownIt = new WeakSet<object>()

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
}

/**
 * Custom markdown-it inline rule running before `link`: intercepts valid
 * `[label](taskr://type/id)` references and emits a dedicated token without
 * re-tokenizing the label. That keeps literal underscores (`_Page_v1_final`),
 * escaped brackets (`[EPIC]`), and formatting chars inside titles 100% intact
 * across round-trips, while inline code (`backticks`) and escapes still run
 * earlier and keep code spans untouched.
 */
function taskrReferenceInlineRule(
  state: MarkdownItInlineState,
  silent: boolean,
): boolean {
  const src = state.src
  const max = state.posMax
  const start = state.pos

  if (src.charCodeAt(start) !== 0x5b /* [ */) {
    return false
  }

  let pos = start + 1
  let labelEnd = -1
  while (pos < max) {
    const code = src.charCodeAt(pos)
    if (code === 0x0a /* \n */) {
      return false
    }
    if (
      code === 0x5c /* \ */ &&
      pos + 1 < max &&
      src.charCodeAt(pos + 1) === 0x5d /* ] */
    ) {
      pos += 2
      continue
    }
    if (code === 0x5d /* ] */) {
      labelEnd = pos
      break
    }
    pos++
  }

  if (labelEnd <= start + 1) {
    return false
  }

  if (labelEnd + 1 >= max || src.charCodeAt(labelEnd + 1) !== 0x28 /* ( */) {
    return false
  }

  const hrefStart = labelEnd + 2
  let hrefEnd = -1
  for (let i = hrefStart; i < max; i++) {
    const code = src.charCodeAt(i)
    if (code === 0x29 /* ) */) {
      hrefEnd = i
      break
    }
    if (code === 0x20 || code === 0x09 || code === 0x0a || code === 0x0d) {
      return false
    }
  }

  if (hrefEnd <= hrefStart) {
    return false
  }

  const href = src.slice(hrefStart, hrefEnd)
  const parsed = parseTaskrUri(href)
  if (parsed === null) {
    return false
  }

  if (!silent) {
    const rawLabel = src.slice(start + 1, labelEnd)
    const label = unescapeReferenceLabel(rawLabel)
    const token = state.push("taskr_reference", "span", 0)
    token.meta = {
      refType: parsed.type,
      refId: parsed.id,
      label,
    }
  }

  state.pos = hrefEnd + 1
  return true
}

function registerTaskrReferenceParser(md: MarkdownItInstance): void {
  if (patchedMarkdownIt.has(md)) {
    return
  }
  patchedMarkdownIt.add(md)

  md.inline.ruler.before("link", "taskr_reference", taskrReferenceInlineRule)
  md.renderer.rules.taskr_reference = (tokens, idx) => {
    const meta = tokens[idx]?.meta
    if (!meta) {
      return ""
    }

    return `<span data-taskr-ref="${escapeHtml(meta.refType)}" data-ref-id="${escapeHtml(meta.refId)}">${escapeHtml(meta.label)}</span>`
  }
}

/**
 * Inline atomic TipTap node for `taskr://` references (`@user`, `@project`,
 * `#issue`, `_knowledge`). Renders as a non-clickable bold primary chip while
 * editing and round-trips losslessly through `tiptap-markdown`.
 */
export const TaskrReference = Node.create({
  name: "taskrReference",
  group: "inline",
  inline: true,
  atom: true,
  selectable: true,
  priority: 1001,

  addAttributes() {
    return {
      refType: {
        default: null,
        rendered: false,
      },
      refId: {
        default: null,
        rendered: false,
      },
      label: {
        default: "",
        rendered: false,
      },
    }
  },

  parseHTML() {
    return [
      {
        tag: "span[data-taskr-ref]",
        getAttrs: (element) => {
          if (!(element instanceof HTMLElement)) {
            return false
          }
          const refType = element.getAttribute("data-taskr-ref")
          const refId = element.getAttribute("data-ref-id")
          if (!refType || !refId) {
            return false
          }
          const parsed = parseTaskrUri(`taskr://${refType}/${refId}`)
          if (parsed === null) {
            return false
          }
          const label = element.textContent ?? ""
          if (label === "") {
            return false
          }

          return {
            refType: parsed.type,
            refId: parsed.id,
            label,
          }
        },
      },
      {
        tag: 'a[href^="taskr://"]',
        getAttrs: (element) => {
          if (!(element instanceof HTMLElement)) {
            return false
          }
          const href = element.getAttribute("href") ?? ""
          const parsed = parseTaskrUri(href)
          if (parsed === null) {
            return false
          }
          const label = unescapeReferenceLabel(element.textContent ?? "")
          if (label === "") {
            return false
          }

          return {
            refType: parsed.type,
            refId: parsed.id,
            label,
          }
        },
      },
    ]
  },

  renderHTML({ node }) {
    const refType = String(node.attrs.refType ?? "")
    const refId = String(node.attrs.refId ?? "")
    const label = String(node.attrs.label ?? "")

    return [
      "span",
      {
        "data-taskr-ref": refType,
        "data-ref-id": refId,
        "data-test": "editor-taskr-ref",
        class:
          "inline-flex items-baseline rounded bg-primary/10 px-1 py-0.5 font-semibold text-primary select-none",
      },
      label,
    ]
  },

  renderText({ node }) {
    return String(node.attrs.label ?? "")
  },

  addStorage() {
    return {
      markdown: {
        serialize(
          state: MarkdownSerializerStateLike,
          node: { attrs: Record<string, unknown> },
        ) {
          const refType = node.attrs.refType as TaskrReferenceType
          const refId = String(node.attrs.refId ?? "")
          const label = String(node.attrs.label ?? "")
          state.text(formatReferenceMarkdown(refType, refId, label), false)
        },
        parse: {
          setup(md: MarkdownItInstance) {
            registerTaskrReferenceParser(md)
          },
        },
      },
    }
  },
})

/** Active `@`, `#`, or `_` trigger range inside a ProseMirror document. */
export type EditorReferenceMatch = {
  from: number
  to: number
  trigger: ReferenceTrigger
  query: string
}

/** Bridge between the ProseMirror plugin and the React popover in MarkdownEditor. */
export type ReferenceAutocompleteController = {
  onMatchChange: (match: EditorReferenceMatch | null, view: EditorView) => void
  onKeyDown: (event: KeyboardEvent, view: EditorView) => boolean
  onBlur: () => void
}

const referenceAutocompletePluginKey = new PluginKey("taskrReferenceAutocomplete")

/**
 * Inspects the collapsed ProseMirror selection and detects an active `@`, `#`
 * or `_` fragment using the shared Unicode detector. Code blocks and inline
 * `code` marks always return null.
 */
export function findEditorReferenceMatch(
  state: EditorState,
): EditorReferenceMatch | null {
  const { selection, doc, schema } = state
  if (!selection.empty) {
    return null
  }

  const { $from } = selection
  if (!$from.parent.isTextblock || $from.parent.type.spec.code) {
    return null
  }

  const codeMark = schema.marks.code
  if (codeMark) {
    const activeMarks = state.storedMarks ?? $from.marks()
    if (activeMarks.some((mark) => mark.type === codeMark)) {
      return null
    }
  }

  // Keep a 1-to-1 correspondence between string indices and ProseMirror
  // offsets inside the textblock: hardBreak maps to "\n" (length 1 = nodeSize 1)
  // and every other inline leaf maps to "\ufffc" repeated nodeSize times.
  const textBeforeCaret = $from.parent.textBetween(
    0,
    $from.parentOffset,
    undefined,
    (leaf) =>
      leaf.type.name === "hardBreak" ? "\n" : "\ufffc".repeat(leaf.nodeSize),
  )

  const fragment = detectReferenceFragment(
    textBeforeCaret,
    textBeforeCaret.length,
  )
  if (fragment === null) {
    return null
  }

  const from = $from.start() + fragment.start
  const to = $from.pos

  if (codeMark && doc.rangeHasMark(from, to, codeMark)) {
    return null
  }

  return {
    from,
    to,
    trigger: fragment.trigger,
    query: fragment.query,
  }
}

type ReferenceAutocompleteOptions = {
  controllerRef: MutableRefObject<ReferenceAutocompleteController | null> | null
}

/**
 * High-priority ProseMirror plugin that tracks `@`, `#`, `_` fragments at the
 * caret and lets the autocomplete popover intercept navigation keys before
 * StarterKit keymaps or ancestor dialog listeners see them.
 */
export const ReferenceAutocomplete = Extension.create<ReferenceAutocompleteOptions>({
  name: "taskrReferenceAutocomplete",
  priority: 1000,

  addOptions() {
    return {
      controllerRef: null,
    }
  },

  addProseMirrorPlugins() {
    const controllerRef = this.options.controllerRef

    return [
      new Plugin({
        key: referenceAutocompletePluginKey,
        props: {
          handleKeyDown(view, event) {
            return controllerRef?.current?.onKeyDown(event, view) ?? false
          },
          handleDOMEvents: {
            blur() {
              controllerRef?.current?.onBlur()
              return false
            },
          },
        },
        view() {
          return {
            update(view) {
              if (!view.editable || !view.hasFocus()) {
                controllerRef?.current?.onMatchChange(null, view)
                return
              }
              controllerRef?.current?.onMatchChange(
                findEditorReferenceMatch(view.state),
                view,
              )
            },
            destroy() {
              controllerRef?.current?.onBlur()
            },
          }
        },
      }),
    ]
  },
})
