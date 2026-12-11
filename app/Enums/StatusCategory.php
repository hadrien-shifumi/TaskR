<?php

namespace App\Enums;

enum StatusCategory: string
{
    case Backlog = 'backlog';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    /**
     * Categories of the work still to do: backlog and in progress.
     *
     * @return list<string>
     */
    public static function openValues(): array
    {
        return [self::Backlog->value, self::InProgress->value];
    }

    /**
     * Categories of the finished work: done and cancelled.
     *
     * @return list<string>
     */
    public static function closedValues(): array
    {
        return [self::Done->value, self::Cancelled->value];
    }
}
