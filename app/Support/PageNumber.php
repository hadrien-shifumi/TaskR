<?php

namespace App\Support;

/**
 * Page arithmetic of the paginated feeds: a page number read from the
 * query string never errors, and an out-of-range page lands on the last
 * slice and reports its real number.
 */
class PageNumber
{
    /**
     * Normalize the page number read from the query string. Anything that
     * is not a positive integer falls back to the first page — a shared URL
     * must never 422 on the page param.
     */
    public static function fromQuery(mixed $value): int
    {
        if (! is_string($value)) {
            return 1;
        }

        return max(1, (int) (IssueFilterSanitizer::positiveInt($value) ?? 1));
    }

    public static function lastPage(int $total, int $perPage): int
    {
        return max(1, (int) ceil($total / $perPage));
    }

    /**
     * Clamp a page into [1, last page].
     */
    public static function clamp(int $page, int $total, int $perPage): int
    {
        return min(max(1, $page), self::lastPage($total, $perPage));
    }

    /**
     * Pagination payload of a clamped page.
     *
     * @return array{currentPage: int, lastPage: int, perPage: int, total: int, from: int|null, to: int|null}
     */
    public static function meta(int $page, int $total, int $perPage): array
    {
        return [
            'currentPage' => $page,
            'lastPage' => self::lastPage($total, $perPage),
            'perPage' => $perPage,
            'total' => $total,
            'from' => $total === 0 ? null : ($page - 1) * $perPage + 1,
            'to' => $total === 0 ? null : min($page * $perPage, $total),
        ];
    }
}
