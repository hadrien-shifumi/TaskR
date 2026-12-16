import { Card, CardContent } from '@/components/ui/card';
import type { ReactNode } from 'react';

type AuthCardProps = {
    title: ReactNode;
    /** Lead paragraph under the title — JSX allowed (role badges, emphasis). */
    description?: ReactNode;
    /** Rendered above the title, inside the card (tabs, flash banner). */
    top?: ReactNode;
    /** Rendered under the content (secondary actions, back links). */
    footer?: ReactNode;
    children?: ReactNode;
};

/**
 * Shared guest card shell: every auth screen sits in the same card, with the
 * same heading scale and spacing.
 */
export function AuthCard({ title, description, top, footer, children }: AuthCardProps) {
    return (
        <Card className="w-full py-6">
            <CardContent className="px-6">
                {top}
                <h1 className="text-[19px] font-semibold tracking-tight">{title}</h1>
                {description ? (
                    <p className="mt-1 mb-4.5 text-sm text-muted-foreground">{description}</p>
                ) : null}
                {children}
                {footer}
            </CardContent>
        </Card>
    );
}
