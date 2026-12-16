import { Card, CardContent } from '@/components/ui/card';
import { ActivitySection } from '@/Pages/Issues/Show/components/activity-section';
import type { ActivityEvent } from '@/Pages/Issues/Show/show-types';

type ActivityEventsCardProps = {
    events: ActivityEvent[];
};

/** The project journal card: every journalled event, newest first, always
 *  expanded — the fold belongs to the issue fiche, not to this feed. */
export function ActivityEventsCard({ events }: ActivityEventsCardProps) {
    return (
        <Card className="py-5" data-test="activity-events">
            <CardContent className="px-5">
                <ActivitySection events={events} />
            </CardContent>
        </Card>
    );
}