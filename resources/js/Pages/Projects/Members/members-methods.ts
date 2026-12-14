/** Shared trigger styling of the per-row actions dropdown. */
export const MENU_TRIGGER_CLASS =
    'grid size-6.5 place-items-center rounded-md text-muted-foreground outline-none hover:bg-accent hover:text-foreground';

/** Resolves a project role to its translated label. */
export const roleLabel = (role: string, t: (key: string) => string) => t(`layout.roles.${role}`);
