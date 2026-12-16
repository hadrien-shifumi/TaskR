import { Deferred } from '@inertiajs/react';
import { ProjectKanbanBoard } from './project-kanban-board';
import { IndexEmptyState } from './index-empty-state';
import type { ProjectBoard } from '../index-types';

type IndexKanbanViewProps = {
    /** Deferred boards, one per accessible project. */
    projectBoards?: ProjectBoard[];
    /** Whether URL filters are active — switches the empty wording. */
    hasActiveFilters: boolean;
};

/** Kanban view: the deferred boards with their loading skeleton and
 *  the shared empty state. */
export function IndexKanbanView({ projectBoards, hasActiveFilters }: IndexKanbanViewProps) {
    return (
        <Deferred
            data="projectBoards"
            fallback={
                <div
                    data-test="kanban-loading"
                    className="space-y-4"
                    aria-busy="true"
                >
                    {[0, 1].map((index) => (
                        <div
                            key={index}
                            className="h-40 animate-pulse rounded-xl border bg-muted/50"
                        />
                    ))}
                </div>
            }
        >
            {/* Children render only once the boards have landed:
             * the page has re-rendered with the resolved prop. */}
            {(projectBoards ?? []).map((board) => (
                <ProjectKanbanBoard key={board.project.id} board={board} />
            ))}
            {(projectBoards ?? []).every((board) =>
                board.columns.every((column) => column.issuesCount === 0),
            ) ? (
                <IndexEmptyState
                    hasActiveFilters={hasActiveFilters}
                    className="px-5 py-10 text-center"
                />
            ) : null}
        </Deferred>
    );
}
