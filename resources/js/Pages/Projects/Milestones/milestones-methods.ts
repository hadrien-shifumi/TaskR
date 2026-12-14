/** Trigger of a row's actions dropdown: icon-only, muted until hovered. */
export const MENU_TRIGGER_CLASS =
    'grid size-6.5 place-items-center rounded-md text-muted-foreground outline-none hover:bg-accent hover:text-foreground';

/** Left padding of a tree row: the base padding comes from the row class,
 *  the nesting depth adds 1.75rem per level. Root rows keep `undefined` so
 *  the `px-4` utility applies unchanged. */
export function milestoneRowIndent(depth: number): string | undefined {
    return depth > 0 ? `${1 + depth * 1.75}rem` : undefined;
}
