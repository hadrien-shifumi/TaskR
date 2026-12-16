import { cn } from '@/lib/utils';
import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/** How long the banner stays up before it fades out, and how long the
 *  fade itself runs (kept in step with the `duration-200` class below). */
const AUTO_DISMISS_DELAY_MS = 5_000;
const FADE_OUT_MS = 200;

type FlashBannerProps = {
    className?: string;
} & Omit<React.ComponentProps<'p'>, 'className' | 'children'>;

/**
 * Success banner driven by the standard Inertia flash message. Renders
 * nothing while the flash is empty. The banner fades out and leaves the
 * DOM a few seconds after it appears; every freshly delivered flash
 * re-arms it, so an earlier dismissal never swallows a later message.
 */
export function FlashBanner({ className = '', ...props }: FlashBannerProps) {
    const { flash } = usePage<{ flash?: { status?: string } }>().props;
    const status = flash?.status || null;
    const [leaving, setLeaving] = useState(false);
    const [gone, setGone] = useState(false);

    useEffect(() => {
        // The flash object arrives fresh with every Inertia visit: re-arm on
        // each one, so a previous dismissal never hides a new message, while
        // a partial reload keeping the same object does not restart the clock.
        setLeaving(false);
        setGone(false);

        if (status === null) {
            return;
        }

        const leaveTimer = setTimeout(() => setLeaving(true), AUTO_DISMISS_DELAY_MS);
        const goneTimer = setTimeout(() => setGone(true), AUTO_DISMISS_DELAY_MS + FADE_OUT_MS);

        return () => {
            clearTimeout(leaveTimer);
            clearTimeout(goneTimer);
        };
    }, [flash]);

    if (status === null || gone) {
        return null;
    }

    return (
        <p
            data-test="flash-banner"
            className={cn(
                'mb-4 rounded-lg border bg-muted/50 px-4 py-2.5 text-sm',
                leaving && 'animate-out fade-out-0 duration-200',
                className,
            )}
            {...props}
        >
            {status}
        </p>
    );
}