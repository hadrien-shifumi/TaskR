import { Banner } from '@/components/banner';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

/** Warning banner nudging the user towards the API tokens section. */
export function AccountSecurityHint() {
    const { t } = useTranslation();

    return (
        <Banner variant="warning" data-test="account-security-hint">
            {t('accountPage.securityHint')}{' '}
            <Link
                href={route('settings.tokens')}
                className="font-medium underline underline-offset-2"
                data-test="account-security-hint-link"
            >
                {t('accountPage.securityHintLink')}
            </Link>
        </Banner>
    );
}
