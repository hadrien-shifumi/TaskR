import { ChartNoAxesColumn, type LucideIcon } from 'lucide-react';

type ChartEmptyStateProps = {
    /** The localized sentence naming what is missing. */
    message: string;
    icon?: LucideIcon;
};

/**
 * Empty state of a chart view: an icon and one sentence, centered in the
 * chart zone (the h-64 height every view reserves for its graph) — never
 * an empty chart nor a misleading zero.
 */
export function ChartEmptyState({ message, icon: Icon = ChartNoAxesColumn }: ChartEmptyStateProps) {
    return (
        <div className="grid h-64 place-items-center px-3 text-center">
            <div
                className="flex flex-col items-center gap-2 text-xs text-muted-foreground"
                data-test="chart-empty"
            >
                <Icon aria-hidden />
                <p>{message}</p>
            </div>
        </div>
    );
}
