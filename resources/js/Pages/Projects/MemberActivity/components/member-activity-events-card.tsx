import { Card, CardContent } from '@/components/ui/card';
import { ActivitySection } from '@/Pages/Issues/Show/components/activity-section';
import type { ActivityEvent } from '@/Pages/Issues/Show/show-types';

type MemberActivityEventsCardProps = {
    events: ActivityEvent[];
};

/** Activity of the member on this project, rendered by the shared journal
 *  section of the issue detail page. */
export function MemberActivityEventsCard({ events }: MemberActivityEventsCardProps) {
    return (
        <Card className="py-5" data-test="activity-events">
            <CardContent className="px-5">
                <ActivitySection events={events} />
            </CardContent>
        </Card>
    );
}
