import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { TimeEntryRow } from '@/types';
import { formatDate } from '@/lib/format-date';
import { formatDuration } from '@/lib/format-duration';
import { parseDuration } from '@/lib/parse-duration';

type EntryDetailDialogProps = {
    /** Entry the dialog opens on; null keeps it closed. */
    entry: TimeEntryRow | null;
    onClose: () => void;
    /** Manager's team view: the entry is read-only everywhere. */
    readOnly?: boolean;
};

/**
 * The entry dialog opened by a weekly card: the issue the entry belongs to,
 * its note and its meta, and the author-only edit / delete controls that
 * used to live on the list row. Both mutations hit the existing time-entry
 * endpoints, so the page lands back on the list with the standard flash.
 */
export function EntryDetailDialog({ entry, onClose, readOnly = false }: EntryDetailDialogProps) {
    return (
        <Dialog
            open={entry !== null}
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            {entry ? <EntryDetailContent entry={entry} onClose={onClose} readOnly={readOnly} /> : null}
        </Dialog>
    );
}

function EntryDetailContent({ entry, onClose, readOnly }: { entry: TimeEntryRow; onClose: () => void; readOnly: boolean }) {
    const { auth } = usePage<{ auth: { user: { id: number } | null } }>().props;
    const { t } = useTranslation();
    const [editing, setEditing] = useState(false);

    const editForm = useForm({
        hours: String(entry.hours),
        worked_at: entry.workedAt.slice(0, 10),
        note: entry.note ?? '',
    });

    // Author-only mutations, same endpoints as the issue fiche.
    const canEdit = !readOnly && auth.user !== null && auth.user.id === entry.authorId;

    const submitEdit = (e: React.FormEvent) => {
        e.preventDefault();
        // Same duration-string input as the issue fiche: normalize to hours.
        const parsed = parseDuration(editForm.data.hours);
        if (parsed === null || parsed < 0.01) {
            editForm.setError('hours', t('issueShow.hoursInvalid'));
            return;
        }
        editForm.transform((data) => ({ ...data, hours: String(parsed) }));
        editForm.patch(route('issues.time-entries.update', [entry.issueId, entry.id]), {
            onSuccess: () => onClose(),
        });
    };

    const removeEntry = () => {
        if (!window.confirm(t('timeEntries.deleteConfirm'))) return;
        router.delete(route('issues.time-entries.destroy', [entry.issueId, entry.id]));
    };

    return (
        <DialogContent className="sm:max-w-md">
            <DialogHeader>
                <DialogTitle className="leading-snug break-words">{entry.issueTitle}</DialogTitle>
                <DialogDescription className="font-mono text-xs tabular-nums">
                    {formatDuration(entry.hours)} · {formatDate(entry.workedAt)}
                </DialogDescription>
            </DialogHeader>

            {readOnly && entry.authorName ? (
                <p className="text-xs text-muted-foreground" data-test="entry-detail-author">
                    {t('myTime.byAuthor', { name: entry.authorName })}
                </p>
            ) : null}

            {editing ? (
                <form onSubmit={submitEdit} className="grid gap-3">
                    <p className="text-xs text-muted-foreground">{t('issueShow.hoursHint')}</p>
                    <div className="grid grid-cols-2 gap-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="entry-edit-hours">{t('myTime.hours')}</Label>
                            <Input
                                id="entry-edit-hours"
                                type="text"
                                inputMode="decimal"
                                placeholder={t('issueShow.hoursPlaceholder')}
                                data-test="entry-edit-hours"
                                value={editForm.data.hours}
                                onChange={(e) => editForm.setData('hours', e.target.value)}
                                aria-invalid={editForm.errors.hours ? true : undefined}
                                required
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="entry-edit-worked-at">{t('myTime.workedDate')}</Label>
                            <Input
                                id="entry-edit-worked-at"
                                type="date"
                                data-test="entry-edit-worked-at"
                                value={editForm.data.worked_at}
                                onChange={(e) => editForm.setData('worked_at', e.target.value)}
                            />
                        </div>
                    </div>
                    {editForm.errors.hours ? (
                        <p className="text-sm text-destructive">{editForm.errors.hours}</p>
                    ) : null}
                    <div className="grid gap-1.5">
                        <Label htmlFor="entry-edit-note">{t('myTime.note')}</Label>
                        <Textarea
                            id="entry-edit-note"
                            placeholder={t('myTime.note')}
                            data-test="entry-edit-note"
                            value={editForm.data.note}
                            onChange={(e) => editForm.setData('note', e.target.value)}
                        />
                    </div>
                    <div className="flex gap-2">
                        <Button type="submit" size="sm" data-test="entry-edit-save" disabled={editForm.processing}>
                            {t('common.save')}
                        </Button>
                        <Button type="button" variant="ghost" size="sm" onClick={() => setEditing(false)}>
                            {t('common.cancel')}
                        </Button>
                    </div>
                </form>
            ) : (
                <>
                    {entry.note ? (
                        <p className="text-[13px] whitespace-pre-wrap text-muted-foreground" data-test="entry-detail-note">
                            {entry.note}
                        </p>
                    ) : null}
                    <DialogFooter>
                        {canEdit ? (
                            <>
                                <Button variant="ghost" data-test="entry-edit" onClick={() => setEditing(true)}>
                                    <Pencil aria-hidden />
                                    {t('myTime.editEntry')}
                                </Button>
                                <Button variant="ghost" data-test="entry-delete" onClick={removeEntry}>
                                    <Trash2 aria-hidden />
                                    {t('myTime.deleteEntry')}
                                </Button>
                            </>
                        ) : null}
                        <Button variant="outline" render={<Link href={route('issues.show', entry.issueId)} />}>
                            {t('myTime.openTicket')}
                        </Button>
                    </DialogFooter>
                </>
            )}
        </DialogContent>
    );
}