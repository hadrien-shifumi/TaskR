import { Button } from '@/components/ui/button';
import { canGoBackInApp } from '@/lib/back-navigation';
import { router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

type BackButtonProps = {
    /** Accessible label; a generic "Back" — the destination is history. */
    label: string;
    /** Canonical parent route used when there is no in-app history. */
    fallback: string;
};

/**
 * The pagebar back button: returns to the referring page through the
 * browser history when the user navigated inside the app, and to the
 * canonical parent route on a fresh visit (deep link, reload) where
 * there is nothing to return to.
 */
export function BackButton({ label, fallback }: BackButtonProps) {
    return (
        <Button
            variant="ghost"
            size="icon"
            aria-label={label}
            data-test="back"
            onClick={() => {
                if (canGoBackInApp()) {
                    window.history.back();
                } else {
                    router.get(fallback);
                }
            }}
        >
            <ArrowLeft aria-hidden />
        </Button>
    );
}