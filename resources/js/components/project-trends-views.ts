import { ChartLine, ChartPie, TrendingUp, type LucideIcon } from 'lucide-react';
import type { ComponentType } from 'react';
import { TicketsByTypePane } from './tickets-by-type-pane';
import { TrendChartPane } from './trend-chart-pane';
import { BurnupPane } from './burnup-pane';
import type { ProjectTrendsProps } from './project-trends-types';

/** A chart view of the project trends card: one rail icon, one pane at a time. */
export interface ChartView {
    /** Identifies the view: rail hook `trends-view-<key>`. */
    key: string;
    /** i18n key of the view title — rail tooltip, accessible name and pane heading. */
    label: string;
    icon: LucideIcon;
    /** Time series views share the period selector (it reloads the `trends` prop); snapshots ignore the period. */
    timeSeries: boolean;
    /** The pane mounted while the view is pressed — the only chart in the card. */
    Pane: ComponentType<ProjectTrendsProps>;
}

/** Every chart view of the card, in rail order. A new graph is one entry here. */
export const PROJECT_TREND_VIEWS: ReadonlyArray<ChartView> = [
    { key: 'trends', label: 'projectHealth.trends', icon: ChartLine, timeSeries: true, Pane: TrendChartPane },
    { key: 'burnup', label: 'projectHealth.charts.burnup', icon: TrendingUp, timeSeries: true, Pane: BurnupPane },
    { key: 'type', label: 'projectHealth.issuesByType', icon: ChartPie, timeSeries: false, Pane: TicketsByTypePane },
];
