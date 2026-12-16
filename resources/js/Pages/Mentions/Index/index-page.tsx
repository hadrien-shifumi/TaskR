import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { CheckCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { MentionsEmpty } from './components/index-mentions-empty';
import { MentionsList } from './components/index-mentions-list';
import type { PageProps } from './index-types';

/**
 * Mentions of the account, every source included: unread first, then
 * recently read ones. Each row says where the mention was written — a
 * comment on an issue, an issue description, a knowledge page.
 */
export default function Index() {
    const { mentions, unreadCount } = usePage<PageProps>().props;
    const { t } = useTranslation();

    const markAllRead = () => {
        router.post(route('mentions.read-all'));
    };

    return (
        <AppLayout
            title={t('mentions.title')}
            subtitle={t('mentions.subtitle')}
            actions={
                unreadCount > 0 ? (
                    <Button
                        variant="outline"
                        size="sm"
                        data-test="mentions-read-all"
                        onClick={markAllRead}
                    >
                        <CheckCheck aria-hidden />
                        {t('mentions.markAllRead')}
                    </Button>
                ) : null
            }
        >
            <Head title={t('mentions.title')} />

            {mentions.length === 0 ? <MentionsEmpty /> : <MentionsList mentions={mentions} />}
        </AppLayout>
    );
}
