import { useTranslation } from 'react-i18next';
import { cn } from 'cn';

export interface ChartLegendItem {
    /** Identifies the item; feeds its `data-test` when `itemTestId` is given. */
    key: string;
    label: string;
    value: string | number;
    /** CSS color of the dot: a design token (`var(--info)`, a label color…). */
    color: string;
}

type ChartLegendProps = {
    items: ChartLegendItem[];
    /** `data-test` of the list. */
    testId?: string;
    /** `data-test` of each item, derived from its key. */
    itemTestId?: (key: string) => string;
    className?: string;
};

/**
 * Legend shared by every chart view: a colored dot, the label and its
 * value, flowing inline and wrapping on narrow panes.
 */
export function ChartLegend({ items, testId, itemTestId, className }: ChartLegendProps) {
    const { t } = useTranslation();

    return (
        <ul
            aria-label={t('projectHealth.charts.legend')}
            className={cn(
                'flex flex-wrap items-center justify-center gap-x-2.5 gap-y-1 text-xs',
                className,
            )}
            data-test={testId}
        >
            {items.map((item) => (
                <li
                    key={item.key}
                    className="flex items-center gap-1.5"
                    data-test={itemTestId?.(item.key)}
                >
                    <span
                        className="size-2 shrink-0 rounded-full"
                        style={{ backgroundColor: item.color }}
                        aria-hidden
                    />
                    <span>{item.label}</span>
                    <span className="font-mono text-muted-foreground tabular-nums">{item.value}</span>
                </li>
            ))}
        </ul>
    );
}
