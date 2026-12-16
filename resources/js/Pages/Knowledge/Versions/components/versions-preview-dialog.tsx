import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { MarkdownView } from '@/components/ui/markdown-view';
import { formatDate } from '@/lib/format-date';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { VersionDetail, VersionItem } from '../versions-types';

type VersionsPreviewDialogProps = {
    version: VersionItem | null;
    pageId: string;
    onDismiss: () => void;
};

/** Read-only preview of one version's body, fetched when it is picked. */
export function VersionsPreviewDialog({ version, pageId, onDismiss }: VersionsPreviewDialogProps) {
    const { t } = useTranslation();
    const [versionContent, setVersionContent] = useState<VersionDetail | null>(null);
    const [loadingVersion, setLoadingVersion] = useState(false);

    // Each picked version (or its clearing) resets the dialog and reloads its body.
    useEffect(() => {
        if (!version) {
            setVersionContent(null);
            setLoadingVersion(false);
            return;
        }

        setVersionContent(null);
        setLoadingVersion(true);

        fetch(route('knowledge.versions.show', { page: pageId, version: version.id }), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
            .then((res) => {
                if (!res.ok) throw new Error('Failed to load version');
                return res.json();
            })
            .then((data: VersionDetail) => {
                setVersionContent(data);
                setLoadingVersion(false);
            })
            .catch(() => setLoadingVersion(false));
    }, [version, pageId]);

    return (
        <Dialog
            open={!!version}
            onOpenChange={(open) => {
                if (!open) onDismiss();
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>
                        {versionContent?.title ?? version?.title}
                    </DialogTitle>
                    <DialogDescription>
                        {versionContent?.editor
                            ? t('knowledge.versions.editedBy', { editor: versionContent.editor })
                            : null}
                        {versionContent?.editor && versionContent?.createdAt ? ' · ' : null}
                        {versionContent?.createdAt ? formatDate(versionContent.createdAt) : null}
                    </DialogDescription>
                </DialogHeader>
                {loadingVersion ? (
                    <p className="py-8 text-center text-sm text-muted-foreground">
                        {t('common.loading')}
                    </p>
                ) : versionContent ? (
                    <div className="rounded-lg border px-5 py-5">
                        <MarkdownView value={versionContent.body} />
                    </div>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}
