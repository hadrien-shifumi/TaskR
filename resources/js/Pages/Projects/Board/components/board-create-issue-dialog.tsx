import { FormDialog } from "@/components/form-dialog";
import { LabelPicker } from "@/components/label-picker";
import { PrioritySelect } from "@/components/priority-select";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
// TipTap (the markdown editor's engine) is a heavy dependency: it rides a
// lazy chunk loaded on first dialog open, not with the page bundle.
const MarkdownEditor = lazy(() =>
    import("@/components/ui/markdown-editor").then((m) => ({ default: m.MarkdownEditor })),
);
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import { lazy, Suspense } from "react";
import { router, useForm } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import type { LabelRef, MilestoneOption, UserRef } from "@/types";
import type { TemplateOption } from "@/Pages/Issues/Index/index-types";

type ProjectOption = { id: string; name: string };
type StatusOption = { id: string; name: string; category: string };

type BoardCreateIssueDialogProps = {
    open: boolean;
    onClose: () => void;
    /** The board's project — preselected on this screen. */
    project: ProjectOption;
    /** Every workspace status, in workspace order (the board columns). */
    statuses: StatusOption[];
    labels: LabelRef[];
    templates: TemplateOption[];
    members: UserRef[];
    /** Milestones of the project — the issue can be born attached to one. */
    milestones: MilestoneOption[];
    /** Status preselected when the dialog opens from a column "+" button. */
    defaultStatusId: string | null;
};

/**
 * Full issue creation dialog of the board (maquette project-board.html,
 * dialog-lg): the project is preselected, the template pre-fills without
 * constraining, and every workspace status is offered. Labels, templates and
 * members are fed by the board page props; their sections hide while the
 * payload does not provide them yet.
 *
 * Wide two-column layout: the writing side (title, description) fills the
 * left column and is the only scrollable area; project, template, status,
 * priority, labels, assignees, due date and estimate sit in a fixed right
 * column. Header and footer stay pinned to the panel. Body rows are `auto`
 * and the grid content starts at the top: stretching them would spread the
 * fields apart and push the description editor away from its label.
 */
export function BoardCreateIssueDialog({
    open,
    onClose,
    project,
    statuses,
    labels,
    templates,
    members,
    milestones,
    defaultStatusId,
}: BoardCreateIssueDialogProps) {
    const { t } = useTranslation();
    const createForm = useForm({
        project_id: project.id,
        title: "",
        description: "",
        status_id: defaultStatusId ?? "",
        priority: "none",
        due_date: "",
        milestone_id: "",
        template: "",
        label_ids: [] as string[],
        assignees: [] as string[],
        estimated_hours: "",
    });

    const createStatusId = createForm.data.status_id || statuses[0]?.id || "";
    const createStatus = statuses.find(
        (status) => status.id === createStatusId,
    );

    const submitCreate = (e: React.FormEvent) => {
        e.preventDefault();
        const estimatedHours = createForm.data.estimated_hours.trim();

        createForm.transform((data) => ({
            ...data,
            // The empty select means "no milestone": the backend expects
            // null, not an empty string, for the nullable ulid rule.
            milestone_id: data.milestone_id || null,
        }));
        createForm.post(route("issues.store"), {
            onSuccess: (page) => {
                onClose();
                createForm.reset();

                // The estimate is not part of issue creation: it rides the
                // dedicated route once the issue exists. Creation redirects
                // to the issue page, whose URL carries the new id.
                const match = /\/issues\/([^/?]+)/.exec(page.url);
                if (match !== null && estimatedHours !== "") {
                    router.post(route("issues.estimate", match[1]), {
                        estimated_hours: estimatedHours,
                    });
                }
            },
        });
    };

    /**
     * Client-side pre-fill: the template defaults fill description, priority
     * and labels so the user sees and edits them before submitting. The
     * selected template is sent along; the server-side merge then becomes a
     * no-op because every key is explicitly provided.
     */
    const applyTemplate = (templateId: string) => {
        const template = templates.find((t) => t.id === templateId);

        // Functional form: in Inertia v3 the object form of setData REPLACES
        // the whole data object, so merging over the previous state keeps the
        // untouched fields (title, project, status, due date, assignees) intact.
        createForm.setData((data) => ({
            ...data,
            template: template ? template.id : "",
            description: template?.description ?? "",
            priority: template?.priority ?? "none",
            label_ids: template ? template.labels.map((l) => l.id) : [],
        }));
    };

    const toggleIssueLabel = (labelId: string) => {
        const current = createForm.data.label_ids;
        createForm.setData(
            "label_ids",
            current.includes(labelId)
                ? current.filter((id) => id !== labelId)
                : [...current, labelId],
        );
    };

    const toggleAssignee = (userId: string) => {
        const current = createForm.data.assignees;
        createForm.setData(
            "assignees",
            current.includes(userId)
                ? current.filter((id) => id !== userId)
                : [...current, userId],
        );
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={(o) => {
                if (!o) onClose();
            }}
            title={t("issues.newIssue")}
            description={t("projectBoard.boardDialogDescription")}
            submitLabel={t("issues.create")}
            processing={createForm.processing}
            contentClassName="max-h-[90vh] sm:max-w-[min(1400px,calc(100vw-2rem))]"
            bodyClassName="grid auto-rows-min content-start gap-6 md:grid-cols-[minmax(0,1fr)_minmax(280px,360px)]"
            scrollableBody
            onSubmit={submitCreate}
        >
            <div
                data-test="issue-redaction"
                className="flex min-h-0 flex-col gap-4"
            >
                <div className="grid gap-2">
                    <Label htmlFor="board-issue-title">
                        {t("issues.fields.title")}
                    </Label>
                    <Input
                        id="board-issue-title"
                        placeholder={t("issues.quickTitlePlaceholder")}
                        value={createForm.data.title}
                        onChange={(e) =>
                            createForm.setData("title", e.target.value)
                        }
                        aria-required="true"
                        autoFocus
                        aria-invalid={
                            createForm.errors.title ? true : undefined
                        }
                    />
                    {createForm.errors.title ? (
                        <p
                            data-test="board-title-error"
                            className="text-sm text-destructive"
                        >
                            {createForm.errors.title}
                        </p>
                    ) : null}
                </div>
                {/* Flex column, not grid: a grid stretches its auto rows to
                    fill the block (align-content defaults to stretch), which
                    leaves a dead band around the "Description" label. Here the
                    label keeps its natural height and the editor (fill) takes
                    the remaining space. */}
                <div
                    data-test="issue-description"
                    className="flex min-h-64 flex-1 flex-col gap-2"
                >
                    <Label>{t("issues.fields.description")}</Label>
                    <Suspense
                        fallback={
                            <div className="min-h-64 animate-pulse rounded-lg border bg-muted/40" aria-hidden="true" />
                        }
                    >
                        <MarkdownEditor
                            fill
                            value={createForm.data.description}
                            onChange={(markdown) =>
                                createForm.setData("description", markdown)
                            }
                        />
                    </Suspense>
                </div>
            </div>
            <div
                data-test="issue-properties"
                className="grid auto-rows-min content-start gap-4"
            >
                <div className="grid gap-2">
                    <Label>{t("issues.fields.project")}</Label>
                    <Select
                        value={createForm.data.project_id}
                        onValueChange={(v) => {
                            if (v) createForm.setData("project_id", v);
                        }}
                    >
                        <SelectTrigger
                            aria-label={t("issues.fields.project")}
                            aria-invalid={
                                createForm.errors.project_id ? true : undefined
                            }
                        >
                            <SelectValue>{project.name}</SelectValue>
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={project.id}>
                                {project.name}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    {createForm.errors.project_id ? (
                        <p className="text-sm text-destructive">
                            {createForm.errors.project_id}
                        </p>
                    ) : null}
                </div>
                {templates.length > 0 ? (
                    <div className="grid gap-2">
                        <Label>{t("issues.template")}</Label>
                        <Select
                            value={createForm.data.template || "none"}
                            onValueChange={(v) => v && applyTemplate(v)}
                        >
                            <SelectTrigger>
                                <SelectValue>
                                    {templates.find(
                                        (t) =>
                                            t.id === createForm.data.template,
                                    )?.name ?? t("issues.noTemplate")}
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="none">
                                    {t("issues.noTemplate")}
                                </SelectItem>
                                {templates.map((t) => (
                                    <SelectItem key={t.id} value={t.id}>
                                        {t.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <p className="text-sm text-muted-foreground">
                            {t("projectBoard.boardTemplateHint")}
                        </p>
                    </div>
                ) : null}
                <div className="grid gap-2">
                    <Label>{t("issues.fields.status")}</Label>
                    <Select
                        value={createStatusId}
                        onValueChange={(v) => {
                            if (v) createForm.setData("status_id", v);
                        }}
                    >
                        <SelectTrigger data-test="board-issue-status">
                            <SelectValue>
                                {createStatus
                                    ? `${createStatus.name} · ${t(`statusCategory.${createStatus.category}`)}`
                                    : t("issues.fields.status")}
                            </SelectValue>
                        </SelectTrigger>
                        <SelectContent>
                            {statuses.map((status) => (
                                <SelectItem key={status.id} value={status.id}>
                                    {status.name} ·{" "}
                                    {t(`statusCategory.${status.category}`)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                <div className="grid gap-2">
                    <Label>{t("issues.fields.priority")}</Label>
                    <PrioritySelect
                        id="board-issue-priority"
                        value={createForm.data.priority}
                        onValueChange={(priority) =>
                            createForm.setData("priority", priority)
                        }
                    />
                </div>
                <div className="grid grid-cols-2 gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="board-issue-due">
                            {t("issues.fields.dueDate")}
                        </Label>
                        <Input
                            id="board-issue-due"
                            type="date"
                            value={createForm.data.due_date}
                            onChange={(e) =>
                                createForm.setData("due_date", e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="board-issue-estimate">
                            {t("projectBoard.estimateHours")}
                        </Label>
                        <Input
                            id="board-issue-estimate"
                            type="number"
                            step="0.5"
                            min="0"
                            placeholder={t("projectBoard.estimatePlaceholder")}
                            value={createForm.data.estimated_hours}
                            onChange={(e) =>
                                createForm.setData(
                                    "estimated_hours",
                                    e.target.value,
                                )
                            }
                        />
                    </div>
                </div>
                {milestones.length > 0 ? (
                    <div className="grid gap-2">
                        <Label>{t("issues.fields.milestone")}</Label>
                        <Select
                            value={createForm.data.milestone_id || "none"}
                            onValueChange={(v) =>
                                createForm.setData(
                                    "milestone_id",
                                    v && v !== "none" ? v : "",
                                )
                            }
                        >
                            <SelectTrigger data-test="board-issue-milestone">
                                <SelectValue>
                                    {createForm.data.milestone_id
                                        ? (milestones.find(
                                              (m) =>
                                                  m.id ===
                                                  createForm.data.milestone_id,
                                          )?.title ?? t("issues.fields.noMilestone"))
                                        : t("issues.fields.noMilestone")}
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="none">
                                    {t("issues.fields.noMilestone")}
                                </SelectItem>
                                {milestones.map((milestone) => (
                                    <SelectItem
                                        key={milestone.id}
                                        value={milestone.id}
                                    >
                                        {milestone.title}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {createForm.errors.milestone_id ? (
                            <p className="text-sm text-destructive">
                                {createForm.errors.milestone_id}
                            </p>
                        ) : null}
                    </div>
                ) : null}
                {labels.length > 0 ? (
                    <div className="grid gap-2">
                        <Label>{t("issues.fields.labels")}</Label>
                        <LabelPicker
                            labels={labels}
                            selectedIds={createForm.data.label_ids}
                            onToggle={toggleIssueLabel}
                        />
                    </div>
                ) : null}
                {members.length > 0 ? (
                    <div className="grid gap-2">
                        <Label>{t("columns.assignees")}</Label>
                        <div className="flex flex-wrap gap-2">
                            {members.map((member) => {
                                const selected =
                                    createForm.data.assignees.includes(
                                        member.id,
                                    );
                                return (
                                    <button
                                        key={member.id}
                                        type="button"
                                        aria-pressed={selected}
                                        onClick={() =>
                                            toggleAssignee(member.id)
                                        }
                                        className={`rounded-md border px-2 py-1 text-xs ${
                                            selected
                                                ? "border-primary bg-primary text-primary-foreground"
                                                : "bg-background text-muted-foreground"
                                        }`}
                                    >
                                        {member.name}
                                    </button>
                                );
                            })}
                        </div>
                        <p className="text-sm text-muted-foreground">
                            {t("projectBoard.severalAssignees")}
                        </p>
                    </div>
                ) : null}
            </div>
        </FormDialog>
    );
}
