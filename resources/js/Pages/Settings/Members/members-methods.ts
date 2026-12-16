import { formatMonthYear } from '@/lib/format-date';

/** The "member since" cell text of a member row, month-year formatted. */
export function formatJoined(date: string | null): string {
    return formatMonthYear(date);
}

/** Classes shared by the row-action dropdown menu triggers. */
export const MENU_TRIGGER_CLASS =
    'grid size-6.5 place-items-center rounded-md text-muted-foreground outline-none hover:bg-accent hover:text-foreground';
