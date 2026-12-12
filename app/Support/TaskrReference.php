<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The taskr:// inline reference grammar, shared by every surface that reads
 * a stored body: the page renderer recognizes the same four types as the
 * frontend, and validates the identifier with the sources of truth of the
 * application — a mention handle for user and project references, a ULID
 * for issue and knowledge references. A URI that does not parse, or whose
 * identifier is malformed, is not a reference at all: callers fall back to
 * their neutral (plain text) rendering instead of guessing.
 */
class TaskrReference
{
    public const URI_PATTERN = '~^taskr://(user|project|issue|knowledge)/([^)\s]+)$~i';

    /**
     * Parse a URL into a reference, or null when it is not a well-formed
     * taskr:// URI (unknown type, malformed handle or identifier).
     *
     * @return array{type: string, id: string}|null
     */
    public static function parseUri(string $url): ?array
    {
        if (preg_match(self::URI_PATTERN, trim($url), $matches) !== 1) {
            return null;
        }

        $type = mb_strtolower($matches[1]);
        $id = $matches[2];

        $valid = in_array($type, ['user', 'project'], true)
            ? MentionParser::isValidHandle($id)
            : Str::isUlid($id);

        return $valid ? ['type' => $type, 'id' => $id] : null;
    }
}
