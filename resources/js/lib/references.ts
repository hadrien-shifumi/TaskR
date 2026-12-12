/**
 * Shared grammar of the taskr:// inline references (`[@Nom](taskr://user/<handle>)`,
 * `[@Projet](taskr://project/<handle>)`, `[#Titre](taskr://issue/<ulid>)`,
 * `[_Titre](taskr://knowledge/<ulid>)`), kept in sync with the backend sources
 * of truth: the handle shape comes from MentionParser, the ULID is a 26-char
 * Crockford base32 identifier. Every surface that writes or reads a reference
 * — the markdown renderer today, the editors tomorrow — goes through these
 * helpers so the stored syntax stays uniform.
 */

import type { Mentionable } from "@/types"

export type TaskrReferenceType = "user" | "project" | "issue" | "knowledge"

export type TaskrReference = {
  type: TaskrReferenceType
  id: string
}

/** A handle: lowercase letters/digits, then letters/digits/dashes/underscores, 2–32 chars. */
const HANDLE_RE = /^[a-z0-9][a-z0-9_-]{1,31}$/i

/** A full ULID: 26 Crockford base32 characters (no I, L, O, U). */
const ULID_RE = /^[0-9A-HJKMNP-TV-Z]{26}$/i

const TASKR_URI_RE = /^taskr:\/\/(user|project|issue|knowledge)\/([^)\s]+)$/i

/** A bare `@handle` in running text: never right after a word char or another @, so e-mails stay untouched. */
export const BARE_HANDLE_RE = /(?<![\w@])@([a-z0-9][a-z0-9_-]{1,31})/gi

/**
 * Whether the URL targets a Taskr reference. Cheap pre-filter: a reference
 * URI never appears in `safeUrl` allowlists, so callers can branch early.
 */
export function isTaskrUri(url: string): boolean {
  return /^taskr:\/\//i.test(url.trim())
}

/**
 * Parses a taskr:// URL into a reference, or null when it is not one:
 * unknown type, malformed handle or malformed ULID all reject, so callers
 * fall back to their neutral rendering instead of guessing.
 */
export function parseTaskrUri(url: string): TaskrReference | null {
  const match = TASKR_URI_RE.exec(url.trim())
  if (match === null) {
    return null
  }
  const type = match[1].toLowerCase() as TaskrReferenceType
  const id = match[2]
  const valid = type === "user" || type === "project" ? HANDLE_RE.test(id) : ULID_RE.test(id)

  return valid ? { type, id } : null
}

/**
 * Builds the markdown of a reference. Square brackets of the label are
 * escaped (a `[EPIC] Titre` stays one label); the id must already be a
 * valid handle or ULID.
 */
export function formatReferenceMarkdown(
  type: TaskrReferenceType,
  id: string,
  label: string,
): string {
  return `[${label.replace(/\]/g, "\\]")}](taskr://${type}/${id})`
}

/**
 * Restores the literal label of a parsed reference: the `\]` escapes written
 * by formatReferenceMarkdown come back as plain `]`.
 */
export function unescapeReferenceLabel(label: string): string {
  return label.replace(/\\]/g, "]")
}

/**
 * Lowercases and strips the diacritics (NFD decomposition) so a query
 * matches regardless of case and accents: "jose" finds "José García".
 */
function normalizeQuery(value: string): string {
  return value
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .trim()
}

/**
 * Client-side filtering of the shared `mentionables` prop behind the `@`
 * autocomplete: a mentionable matches when the query is a prefix of or a
 * substring of its handle, or of its full name, or of any word of its name
 * (first name or last name alone). Prefix matches rank before mid-string
 * matches, the relative order is kept within each tier, and the list is
 * truncated to `limit` (8, the size the autocomplete renders). An empty
 * query keeps the first `limit` entries in their input order.
 */
export function filterMentionables(
  mentionables: Mentionable[],
  query: string,
  limit = 8,
): Mentionable[] {
  const normalized = normalizeQuery(query)

  if (normalized === "") {
    return mentionables.slice(0, limit)
  }

  const prefixMatches: Mentionable[] = []
  const substringMatches: Mentionable[] = []

  for (const mentionable of mentionables) {
    const handle = normalizeQuery(mentionable.handle)
    const fullName = normalizeQuery(mentionable.name)
    const words = fullName.split(/[\s-]+/).filter(Boolean)

    const isPrefix =
      handle.startsWith(normalized) ||
      fullName.startsWith(normalized) ||
      words.some((word) => word.startsWith(normalized))

    const isMatch =
      isPrefix || handle.includes(normalized) || fullName.includes(normalized)

    if (isPrefix) {
      prefixMatches.push(mentionable)
    } else if (isMatch) {
      substringMatches.push(mentionable)
    }
  }

  return [...prefixMatches, ...substringMatches].slice(0, limit)
}
