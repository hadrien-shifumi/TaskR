import { Fragment, useState, type FormEvent, type ReactNode } from "react";
import { FormDialog } from "@/components/form-dialog";
import { initials } from "@/components/issue-badges";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Sheet, SheetContent } from "@/components/ui/sheet";
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Link, router, useForm, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import {
    AtSign,
    BookOpen,
    ChevronDown,
    Clock,
    Folder,
    Home,
    ListChecks,
    LogOut,
    Menu,
    MessageSquare,
    PanelLeftClose,
    PanelLeftOpen,
    Plus,
    SlidersHorizontal,
    Trash2,
} from "lucide-react";
import type { LucideIcon } from "lucide-react";
import type { PageSharedProps } from "@/types";
import { cn } from "@/lib/utils";
import { LanguageSwitcher } from "@/components/language-switcher";
import { TimerWidget } from "@/components/timer-widget";

interface AppLayoutProps {
    /** Pagebar title — a string, or a node when badges sit next to it. */
    title?: ReactNode;
    /** Muted sentence rendered next to the pagebar title. */
    subtitle?: string;
    /** Content rendered before the title (back buttons, view switchers). */
    leading?: ReactNode;
    /** Page-level controls rendered at the right end of the pagebar. */
    actions?: ReactNode;
    children: ReactNode;
}

type NavItem = {
    label: string;
    route: string;
    prefix: string;
    icon: LucideIcon;
    /** Shared prop rendered as a count pill when positive. */
    badge?: "unreadMentions";
    /** Instance feature flag; the item renders only when it is on. */
    feature?: "chat";
};

type NavSection = {
    /** i18n key of the section label; omitted for ungrouped items. */
    label?: string;
    items: NavItem[];
};

/** Nav entries grouped by family; unlabelled sections stay flat. */
const NAV_SECTIONS: NavSection[] = [
    {
        items: [
            { label: "nav.home", route: "home", prefix: "/", icon: Home },
            {
                label: "nav.chatbot",
                route: "chatbot.index",
                prefix: "/chatbot",
                icon: MessageSquare,
                feature: "chat",
            },
            {
                label: "nav.myTime",
                route: "my-time.show",
                prefix: "/my-time",
                icon: Clock,
            },
            {
                label: "nav.mentions",
                route: "mentions.index",
                prefix: "/mentions",
                icon: AtSign,
                badge: "unreadMentions",
            },
        ],
    },
    {
        label: "nav.sections.projects",
        items: [
            {
                label: "nav.projects",
                route: "projects.index",
                prefix: "/projects",
                icon: Folder,
            },
            {
                label: "nav.issues",
                route: "issues.index",
                prefix: "/issues",
                icon: ListChecks,
            },
        ],
    },
    {
        label: "nav.sections.knowledge",
        items: [
            {
                label: "nav.knowledge",
                route: "knowledge.index",
                prefix: "/knowledge",
                icon: BookOpen,
            },
            {
                label: "knowledge.trash.nav",
                route: "knowledge.trash",
                prefix: "/knowledge/trash",
                icon: Trash2,
            },
        ],
    },
    {
        items: [
            {
                label: "nav.settings",
                route: "settings.statuses",
                prefix: "/settings",
                icon: SlidersHorizontal,
            },
        ],
    },
];

/** localStorage key of the desktop sidebar's collapsed state. The layout
 *  remounts on every Inertia page, so the preference lives here rather
 *  than in component state alone. */
const SIDEBAR_COLLAPSED_KEY = "sidebar-collapsed";

/** Desktop sidebar collapsed state, persisted in localStorage: the layout
 *  remounts on every navigation, and a fresh browser starts expanded. */
function useSidebarCollapsed(): [boolean, () => void] {
    const [collapsed, setCollapsed] = useState(() => {
        try {
            return localStorage.getItem(SIDEBAR_COLLAPSED_KEY) === "1";
        } catch {
            return false;
        }
    });

    const toggle = () => {
        const next = !collapsed;
        setCollapsed(next);
        try {
            localStorage.setItem(SIDEBAR_COLLAPSED_KEY, next ? "1" : "0");
        } catch {
            // Storage unavailable: the toggle still works for this session.
        }
    };

    return [collapsed, toggle];
}

/** Workspace switcher dropdown + creation dialog, shared by the desktop
 *  sidebar and the mobile navigation drawer. `collapsed` renders the
 *  icon-only variant of the collapsed desktop rail; the mobile drawer
 *  keeps the full control. */
function WorkspaceSwitcher({ collapsed = false }: { collapsed?: boolean }) {
    const { workspace, workspaces, auth } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const [creatingWorkspace, setCreatingWorkspace] = useState(false);
    const workspaceForm = useForm({ name: "" });

    const submitWorkspace = (event: FormEvent) => {
        event.preventDefault();
        workspaceForm.post(route("workspaces.store"), {
            onSuccess: () => {
                setCreatingWorkspace(false);
                workspaceForm.reset();
            },
        });
    };

    if (!workspace) {
        return null;
    }

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger
                    aria-label={t("layout.switchWorkspace")}
                    title={collapsed ? workspace.name : undefined}
                    className={cn(
                        "flex w-full items-center gap-2 rounded-lg border bg-card px-2.5 py-2 text-left shadow-xs transition-colors hover:bg-accent",
                        collapsed && "justify-center px-0",
                    )}
                >
                    <span className="grid size-5.5 shrink-0 place-items-center rounded-md bg-primary/25 text-[11px] font-bold text-primary-strong">
                        {initials(workspace.name)}
                    </span>
                    {collapsed ? null : (
                        <>
                            <span className="min-w-0 flex-1 truncate text-[13px] font-medium">
                                {workspace.name}
                            </span>
                            <ChevronDown className="size-3.5 shrink-0 text-muted-foreground" />
                        </>
                    )}
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" className="w-56">
                    <DropdownMenuGroup>
                        <DropdownMenuLabel>
                            {t("layout.yourWorkspaces")}
                        </DropdownMenuLabel>
                        {workspaces.map((ws) => (
                            <DropdownMenuItem
                                key={ws.id}
                                onClick={() =>
                                    router.post(
                                        route(
                                            "workspaces.switch",
                                            ws.id,
                                        ),
                                    )
                                }
                            >
                                {ws.name}
                                {ws.id === workspace.id ? (
                                    <span
                                        aria-hidden
                                        className="ml-auto text-primary"
                                    >
                                        •
                                    </span>
                                ) : null}
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuGroup>
                    {auth.canCreateWorkspace ? (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                onClick={() => setCreatingWorkspace(true)}
                                data-test="workspace-switcher-create"
                            >
                                <Plus aria-hidden />
                                {t("layout.createWorkspace")}…
                            </DropdownMenuItem>
                        </>
                    ) : null}
                </DropdownMenuContent>
            </DropdownMenu>
            {/* The creation entry follows the instance's rule (public:
                everyone; private: instance administrators only) — the
                server refuses the others anyway. */}
            {auth.canCreateWorkspace ? (
                <FormDialog
                    open={creatingWorkspace}
                    onOpenChange={setCreatingWorkspace}
                    title={t("layout.createWorkspace")}
                    description={t("layout.createWorkspaceDescription")}
                    submitLabel={t("layout.createWorkspace")}
                    processing={workspaceForm.processing}
                    onSubmit={submitWorkspace}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="new-workspace-name">{t("common.name")}</Label>
                        <Input
                            id="new-workspace-name"
                            name="name"
                            placeholder="Studio Nova"
                            autoFocus
                            value={workspaceForm.data.name}
                            onChange={(event) =>
                                workspaceForm.setData(
                                    "name",
                                    event.target.value,
                                )
                            }
                            aria-invalid={workspaceForm.errors.name ? true : undefined}
                        />
                        {workspaceForm.errors.name ? (
                            <p className="text-sm text-destructive">
                                {workspaceForm.errors.name}
                            </p>
                        ) : null}
                    </div>
                </FormDialog>
            ) : null}
        </>
    );
}

/** Navigation entries grouped by families. `onNavigate` lets the mobile
 *  drawer close itself after a link tap; the desktop sidebar omits it.
 *  `collapsed` renders the desktop rail's icon-only variant: labels move
 *  to `sr-only` + tooltip, section labels and sub-lists step aside. */
function NavLinks({
    onNavigate,
    collapsed = false,
}: {
    onNavigate?: () => void;
    collapsed?: boolean;
}) {
    const { unreadMentions, features, navProjects, navManagedProjects } = usePage<PageSharedProps>().props;
    const { url } = usePage();
    const { t } = useTranslation();

    const managedProjects = navManagedProjects ?? [];

    const isActive = (item: NavItem) => {
        if (item.prefix === "/") return url === "/";
        // Knowledge stays active on its sub-pages, except the trash
        // which has its own nav entry.
        if (item.route === "knowledge.index") {
            return url.startsWith("/knowledge") && !url.startsWith("/knowledge/trash");
        }
        // "My time" stays active on its own page only: the team view has
        // its own "Project" sub-entry, so the family never lights twice.
        if (item.route === "my-time.show") {
            return url.startsWith("/my-time") && !url.startsWith("/my-time/project");
        }
        return url.startsWith(item.prefix);
    };

    // A project entry stays active on every screen of that project
    // (health, board, issues, milestones, …).
    const isProjectActive = (projectId: string) =>
        url === `/projects/${projectId}` || url.startsWith(`/projects/${projectId}/`);

    return (
        <>
            {NAV_SECTIONS.map((section, sectionIndex) => {
                // Feature-gated items render only when their flag is on
                // (the server 404s the section's pages behind it anyway).
                const items = section.items
                    .filter(
                        (item) => item.feature === undefined || features[item.feature],
                    )
                    .map((item) => {
                    const Icon = item.icon;
                    const link = (
                        <Link
                            key={item.label}
                            href={route(item.route)}
                            onClick={onNavigate}
                            prefetch="hover"
                            aria-current={
                                isActive(item) ? "page" : undefined
                            }
                            title={collapsed ? t(item.label) : undefined}
                            className={cn(
                                "flex items-center gap-2.5 rounded-lg px-2.5 py-1.75 text-sm text-muted-foreground transition-colors hover:bg-secondary hover:text-foreground aria-[current=page]:bg-secondary aria-[current=page]:font-medium aria-[current=page]:text-foreground",
                                collapsed && "relative w-full justify-center",
                            )}
                        >
                            <Icon className="size-4 shrink-0" aria-hidden />
                            <span className={cn(collapsed && "sr-only")}>
                                {t(item.label)}
                            </span>
                            {item.badge === "unreadMentions" &&
                            unreadMentions > 0 ? (
                                collapsed ? (
                                    <span
                                        data-test="mentions-badge"
                                        aria-hidden
                                        className="absolute top-1 right-1 size-1.5 rounded-full bg-primary"
                                    />
                                ) : (
                                    <span
                                        data-test="mentions-badge"
                                        title={t("mentions.title")}
                                        className="ml-auto grid min-w-5 shrink-0 place-items-center rounded-full bg-primary px-1.5 text-[10px] font-semibold leading-4 text-primary-foreground"
                                    >
                                        {unreadMentions}
                                    </span>
                                )
                            ) : null}
                        </Link>
                    );

                    // The "My time" entry grows a sub-menu for managers
                    // (the shared `navManagedProjects` prop): the parent
                    // link stays the personal page, a "My time" sub-entry
                    // mirrors it and a "Project" sub-entry opens the team
                    // view on the first managed project. Sub-entries
                    // indent with `ml-5` and stack with the nav-list gap.
                    // The collapsed rail keeps the parent icon only.
                    if (
                        item.route === "my-time.show" &&
                        managedProjects.length > 0 &&
                        !collapsed
                    ) {
                        return (
                            <Fragment key={item.label}>
                                {link}
                                <div className="flex flex-col gap-1.5" data-test="nav-my-time-sublist">
                                    <Link
                                        href={route("my-time.show")}
                                        onClick={onNavigate}
                                        prefetch="hover"
                                        aria-current={
                                            isActive(item) ? "page" : undefined
                                        }
                                        className="ml-5 truncate rounded-md py-1 pr-2.5 pl-2 text-[13px] text-muted-foreground transition-colors hover:bg-secondary hover:text-foreground aria-[current=page]:bg-secondary aria-[current=page]:font-medium aria-[current=page]:text-foreground"
                                        data-test="nav-my-time-personal"
                                    >
                                        {t("nav.myTimePersonal")}
                                    </Link>
                                    <Link
                                        href={route("my-time.project", managedProjects[0].id)}
                                        onClick={onNavigate}
                                        prefetch="hover"
                                        aria-current={
                                            url.startsWith("/my-time/project") ? "page" : undefined
                                        }
                                        className="ml-5 truncate rounded-md py-1 pr-2.5 pl-2 text-[13px] text-muted-foreground transition-colors hover:bg-secondary hover:text-foreground aria-[current=page]:bg-secondary aria-[current=page]:font-medium aria-[current=page]:text-foreground"
                                        data-test="nav-my-time-project"
                                    >
                                        {t("nav.myTimeProject")}
                                    </Link>
                                </div>
                            </Fragment>
                        );
                    }

                    // The Projects entry grows a sub-list of the workspace's
                    // projects (the shared `navProjects` prop): the link
                    // above stays the index, each entry below jumps straight
                    // to the project's fiche. Sub-entries indent with `ml-5`
                    // and stack with the nav-list gap (`gap-1.5`). The
                    // collapsed rail keeps the parent icon only.
                    if (
                        item.route !== "projects.index" ||
                        navProjects.length === 0 ||
                        collapsed
                    ) {
                        return link;
                    }

                    return (
                        <Fragment key={item.label}>
                            {link}
                            <div className="flex flex-col gap-1.5" data-test="nav-projects-sublist">
                                {navProjects.map((project) => (
                                    <Link
                                        key={project.id}
                                        href={route("projects.health", project.id)}
                                        onClick={onNavigate}
                                        prefetch="hover"
                                        aria-current={
                                            isProjectActive(project.id)
                                                ? "page"
                                                : undefined
                                        }
                                        className="ml-5 truncate rounded-md py-1 pr-2.5 pl-2 text-[13px] text-muted-foreground transition-colors hover:bg-secondary hover:text-foreground aria-[current=page]:bg-secondary aria-[current=page]:font-medium aria-[current=page]:text-foreground"
                                    >
                                        {project.name}
                                    </Link>
                                ))}
                            </div>
                        </Fragment>
                    );
                });

                // Labelled families get a mono section label above their
                // links, in the sidebar as in the mobile drawer. The
                // collapsed rail hides the labels and keeps the entries
                // flat, icon-only.
                if (!section.label || collapsed) {
                    // Flat entries stay direct children of the nav.
                    return items.map((item, itemIndex) => (
                        <Fragment key={`ungrouped-${sectionIndex}-${itemIndex}`}>{item}</Fragment>
                    ));
                }

                return (
                    <section
                        key={section.label}
                        data-test="nav-section"
                        className="flex w-full flex-col gap-1.5"
                    >
                        {/* nowrap: mid-transition the rail is narrower than
                            the label — one clipped line beats a re-wrap. */}
                        <p className="px-2 pt-3.5 pb-1 font-mono text-[12px] tracking-[0.08em] whitespace-nowrap uppercase text-muted-foreground">
                            {t(section.label)}
                        </p>
                        {items}
                    </section>
                );
            })}
        </>
    );
}

/** Language switcher + account menu, pinned to the bottom of the sidebar
 *  and of the mobile drawer. `collapsed` renders the icon-only variant
 *  of the collapsed desktop rail. */
function AccountBlock({ collapsed = false }: { collapsed?: boolean }) {
    const { auth, workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    if (!auth.user) {
        return null;
    }

    return (
        <div className="mt-auto flex flex-col gap-1 border-t px-2 pt-3 pb-3.5">
            <LanguageSwitcher collapsed={collapsed} />
            <DropdownMenu>
                <DropdownMenuTrigger
                    aria-label={t("layout.accountMenu")}
                    title={collapsed ? auth.user.name : undefined}
                    className={cn(
                        "flex w-full items-center gap-2.5 rounded-lg py-1 text-left",
                        collapsed && "justify-center",
                    )}
                >
                    <span className="grid size-6.5 shrink-0 place-items-center rounded-full border border-primary/25 bg-primary/20 text-[10px] font-semibold tracking-wide text-primary-strong">
                        {initials(auth.user.name)}
                    </span>
                    {collapsed ? null : (
                        <span className="min-w-0">
                            <span className="block truncate text-[13px] font-medium">
                                {auth.user.name}
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                {t(
                                    `layout.roles.${workspace?.role ?? "member"}`,
                                )}
                            </span>
                        </span>
                    )}
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    align="start"
                    side="top"
                    className="w-48"
                >
                    <DropdownMenuGroup>
                        <DropdownMenuLabel>
                            {auth.user.email}
                        </DropdownMenuLabel>
                        <DropdownMenuItem
                            onClick={() =>
                                router.post(route("logout"))
                            }
                        >
                            <LogOut aria-hidden />
                            {t("layout.logOut")}
                        </DropdownMenuItem>
                    </DropdownMenuGroup>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}

/** Maquette shell: fixed sidebar (brand, workspace switcher, nav, user) +
 *  sticky pagebar (title, subtitle, actions) above the page body. The
 *  desktop sidebar folds into an icon rail from its toggle, the preference
 *  persisted in localStorage; on mobile the sidebar becomes a drawer
 *  opened from the pagebar's menu button. */
export default function AppLayout({
    title,
    subtitle,
    leading,
    actions,
    children,
}: AppLayoutProps) {
    const { auth } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const [menuOpen, setMenuOpen] = useState(false);
    const [sidebarCollapsed, toggleSidebar] = useSidebarCollapsed();

    // One toggle, two homes: beside the brand name when expanded, on its
    // own centred row on the collapsed rail.
    const sidebarToggle = (
        <Button
            variant="ghost"
            size="icon"
            className="size-7 shrink-0 text-muted-foreground hover:text-foreground"
            aria-label={
                sidebarCollapsed
                    ? t("layout.expandSidebar")
                    : t("layout.collapseSidebar")
            }
            aria-expanded={!sidebarCollapsed}
            onClick={toggleSidebar}
            data-test="sidebar-collapse-toggle"
        >
            {sidebarCollapsed ? (
                <PanelLeftOpen aria-hidden />
            ) : (
                <PanelLeftClose aria-hidden />
            )}
        </Button>
    );

    return (
        <div
            className={cn(
                "grid min-h-dvh grid-cols-1 bg-background pt-[env(safe-area-inset-top)] lg:pt-0",
                // The rail folds open and closed with a width transition
                // instead of snapping; reduced motion keeps the instant fold.
                "lg:transition-[grid-template-columns] lg:duration-150 lg:ease-out lg:motion-reduce:transition-none",
                sidebarCollapsed
                    ? "lg:grid-cols-[64px_1fr]"
                    : "lg:grid-cols-[232px_1fr]",
            )}
        >
            <aside className="hidden lg:sticky lg:top-0 lg:flex lg:h-dvh lg:flex-col lg:gap-1 lg:overflow-x-hidden lg:overflow-y-auto lg:border-r lg:bg-sidebar lg:pl-[max(0.75rem,env(safe-area-inset-left))] lg:pr-[max(0.75rem,env(safe-area-inset-right))] lg:pt-[env(safe-area-inset-top)] lg:pb-[env(safe-area-inset-bottom)] lg:text-sidebar-foreground">
                <div
                    className={cn(
                        "flex items-center gap-2.5 px-2 pt-4 pb-3.5",
                        sidebarCollapsed && "justify-center",
                    )}
                >
                    <img
                        src="/assets/taskr-app-icon.svg"
                        alt=""
                        aria-hidden
                        className="size-6.5 shrink-0 rounded-[7px]"
                    />
                    {sidebarCollapsed ? null : (
                        <>
                            <span className="min-w-0 flex-1 truncate text-[15px] font-semibold tracking-tight">
                                Taskr
                            </span>
                            {sidebarToggle}
                        </>
                    )}
                </div>
                {sidebarCollapsed ? (
                    <div className="flex justify-center pb-2">{sidebarToggle}</div>
                ) : null}

                <WorkspaceSwitcher collapsed={sidebarCollapsed} />

                {sidebarCollapsed ? null : (
                    <p className="px-2 pt-3.5 pb-1 font-mono text-[12px] tracking-[0.08em] uppercase text-muted-foreground">
                        {t("layout.workspaceLabel")}
                    </p>
                )}

                <nav
                    className="flex w-full flex-col items-start gap-1.5"
                    aria-label={t("nav.mainNav")}
                >
                    <NavLinks collapsed={sidebarCollapsed} />
                </nav>

                {auth.user ? (
                    <AccountBlock collapsed={sidebarCollapsed} />
                ) : null}
            </aside>

            <Sheet open={menuOpen} onOpenChange={setMenuOpen}>
                <SheetContent side="left" className="p-0" data-test="mobile-nav-drawer">
                    <div className="flex items-center gap-2.5 pl-[max(1rem,env(safe-area-inset-left))] pr-4 pt-[max(1rem,env(safe-area-inset-top))] pb-3.5">
                        <img
                            src="/assets/taskr-app-icon.svg"
                            alt=""
                            aria-hidden
                            className="size-6.5 shrink-0 rounded-[7px]"
                        />
                        <span className="text-[15px] font-semibold tracking-tight">
                            Taskr
                        </span>
                    </div>

                    <div className="pl-[max(0.75rem,env(safe-area-inset-left))] pr-3">
                        <WorkspaceSwitcher />
                    </div>

                    <p className="pl-[max(1rem,env(safe-area-inset-left))] pr-4 pt-3.5 pb-1 font-mono text-[12px] tracking-[0.08em] uppercase text-muted-foreground">
                        {t("layout.workspaceLabel")}
                    </p>

                    <nav
                        className="flex w-full flex-col items-start gap-1.5 pl-[max(0.75rem,env(safe-area-inset-left))] pr-3 pb-[max(1rem,env(safe-area-inset-bottom))]"
                        aria-label={t("nav.mainNav")}
                    >
                        <NavLinks onNavigate={() => setMenuOpen(false)} />
                    </nav>

                    {auth.user ? <AccountBlock /> : null}
                </SheetContent>
            </Sheet>

            <div className="flex min-w-0 flex-col">
                {title || actions || leading ? (
                    <header className="sticky top-[env(safe-area-inset-top)] z-20 border-b bg-background/88 backdrop-blur lg:top-0">
                        <div className="flex flex-wrap items-center gap-3 pl-[max(1rem,env(safe-area-inset-left))] pr-[max(1rem,env(safe-area-inset-right))] pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:gap-4 lg:pt-[max(0.875rem,env(safe-area-inset-top))] lg:pb-[max(0.875rem,env(safe-area-inset-bottom))]">
                            <div className="flex min-w-0 flex-wrap items-center gap-2.5">
                                {auth.user ? (
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="-ml-2 lg:hidden"
                                        aria-label={t("layout.menu")}
                                        aria-haspopup="dialog"
                                        onClick={() => setMenuOpen(true)}
                                        data-test="mobile-menu-button"
                                    >
                                        <Menu aria-hidden />
                                    </Button>
                                ) : null}
                                {leading}
                                {title ? (
                                    <h1 className="flex flex-wrap items-center gap-2.5 text-[17px] leading-tight font-semibold tracking-tight">
                                        {title}
                                    </h1>
                                ) : null}
                                {subtitle ? (
                                    <span className="hidden text-sm text-muted-foreground sm:inline">
                                        {subtitle}
                                    </span>
                                ) : null}
                            </div>
                            {actions ? (
                                <div className="flex w-full flex-wrap items-center gap-2 lg:w-auto lg:flex-1 lg:justify-end lg:gap-4">
                                    {actions}
                                </div>
                            ) : null}
                        </div>
                    </header>
                ) : null}

                <main
                    className="w-full pl-[max(1rem,env(safe-area-inset-left))] pr-[max(1rem,env(safe-area-inset-right))] pt-7 pb-[max(1.75rem,env(safe-area-inset-bottom))] lg:pt-[max(1.75rem,env(safe-area-inset-top))] lg:pb-[max(1.75rem,env(safe-area-inset-bottom))]"
                >
                    {children}
                </main>
            </div>

            <TimerWidget />
        </div>
    );
}
