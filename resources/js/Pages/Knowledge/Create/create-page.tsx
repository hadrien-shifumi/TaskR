import AppLayout from '@/layouts/app-layout';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import type { PageProps } from './create-types';
import { KnowledgeForm } from './components/create-knowledge-form';

export default function KnowledgeCreate() {
    const { t } = useTranslation();
    const { projects, prefillProject, prefillParent, prefillParentTitle, prefillTitle } =
        usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;

    return (
        <AppLayout
            title={t('knowledge.title')}
            subtitle={workspace?.name}
            actions={
                <Link
                    href={route('knowledge.index')}
                    className="flex items-center gap-1.5 text-sm text-muted-foreground transition-colors hover:text-foreground"
                >
                    <ArrowLeft className="size-4" aria-hidden />
                    {t('knowledge.backToList')}
                </Link>
            }
        >
            <Head title={t('knowledge.newPage')} />

            <KnowledgeForm
                projects={projects}
                prefillProject={prefillProject}
                prefillParent={prefillParent}
                prefillParentTitle={prefillParentTitle}
                prefillTitle={prefillTitle}
            />
        </AppLayout>
    );
}
