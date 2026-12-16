import { TimesheetGridTable } from '@/components/timesheet-grid';
import { useTranslation } from 'react-i18next';
import type { TimesheetGrid } from '@/types';
import type { PageProps } from '../project-types';

type ProjectGridProps = {
    grid: PageProps['grid'];
    /** Monday of the displayed week, `YYYY-MM-DD`. */
    weekStart: string;
    /** Issue row of the grid currently filtered in the entries list. */
    activeIssueId: string | null;
    /** Toggle the filter of a grid row (click again to clear it). */
    onToggleIssue: (issueId: string) => void;
};

/** The team's weekly grid, strictly read-only: no line can be added,
 *  edited or deleted here — a logged row only carries the filter of the
 *  entries list through its issue toggle. */
export function ProjectGrid({ grid, weekStart, activeIssueId, onToggleIssue }: ProjectGridProps) {
    const { t } = useTranslation();

    return grid.length === 0 ? (
        <p className="rounded-xl border bg-card px-4 py-6 text-center text-sm text-muted-foreground" data-test="team-grid-empty">
            {t('myTime.projectGridEmpty')}
        </p>
    ) : (
        <>
            <p className="text-sm text-muted-foreground">{t('myTime.projectGridHint')}</p>
            <TimesheetGridTable
                weekStart={weekStart}
                existing={grid as TimesheetGrid[]}
                lines={[]}
                errors={{}}
                sentLineMap={[]}
                activeIssueId={activeIssueId}
                onToggleIssue={onToggleIssue}
                onCellChange={() => {}}
                onNoteChange={() => {}}
                onRemoveLine={() => {}}
            />
        </>
    );
}
