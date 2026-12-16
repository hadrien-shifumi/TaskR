import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

type AuthTab = 'login' | 'register';

type AuthTabsProps = {
    /** The tab the current page renders as selected. */
    active: AuthTab;
    /** Return target forwarded to the other tab (invitation acceptance). */
    redirect?: string;
};

/** Login / sign-up switch shared by the two guest forms. */
export function AuthTabs({ active, redirect }: AuthTabsProps) {
    const { t } = useTranslation();

    const target = (tab: AuthTab) => route(tab, redirect ? { redirect } : undefined);
    const tabs: { key: AuthTab; label: string }[] = [
        { key: 'login', label: t('auth.loginTab') },
        { key: 'register', label: t('auth.signupTab') },
    ];

    return (
        <div
            role="tablist"
            aria-label={t('auth.accessMode')}
            className="mb-4.5 flex gap-0.5 rounded-md border bg-secondary p-0.75"
        >
            {tabs.map((tab) =>
                tab.key === active ? (
                    <span
                        key={tab.key}
                        role="tab"
                        aria-selected="true"
                        className="flex h-7.5 flex-1 items-center justify-center rounded-[6px] bg-card text-[13px] font-medium shadow-xs"
                    >
                        {tab.label}
                    </span>
                ) : (
                    <Link
                        key={tab.key}
                        role="tab"
                        aria-selected="false"
                        href={target(tab.key)}
                        className="flex h-7.5 flex-1 items-center justify-center rounded-[6px] text-[13px] font-medium text-muted-foreground hover:text-foreground"
                        data-test={tab.key === 'register' ? 'login-signup-tab' : undefined}
                    >
                        {tab.label}
                    </Link>
                ),
            )}
        </div>
    );
}
