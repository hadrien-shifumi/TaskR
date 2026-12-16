import { FormDialog } from '@/components/form-dialog';
import { LabelPicker } from '@/components/label-picker';
import { PrioritySelect } from '@/components/priority-select';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useForm } from '@inertiajs/react';
import { Suspense, lazy, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import type { LabelOption, TemplateRow } from '../templates-types';

// TipTap (the markdown editor's engine) is a heavy dependency: it rides a
// lazy chunk loaded on first editor open, not with the page bundle.
const MarkdownEditor = lazy(() =>
    import('@/components/ui/markdown-editor').then((m) => ({ default: m.MarkdownEditor })),
);

type TemplateFormDialogProps = {
    open: boolean;
    /** Template being edited, or null in create mode. */
    template: TemplateRow | null;
    labels: LabelOption[];
    onClose: () => void;
};

/** Create/edit dialog for an issue template; `template` selects the mode. */
export function TemplateFormDialog({ open, template, labels, onClose }: TemplateFormDialogProps) {
    const { t } = useTranslation();
    // Body pre-filled in the create dialog (maquette: "corps markdown prérempli").
    const form = useForm({
        name: '',
        description: t('templatesPage.defaultBody'),
        priority: 'none',
        label_ids: [] as string[],
    });

    // Seed at open: edit mode reuses the row's values, create mode resets.
    useEffect(() => {
        if (template) {
            form.setData({
                name: template.name,
                description: template.description ?? '',
                priority: template.priority ?? 'none',
                label_ids: template.labels.map((label) => label.id),
            });
        } else {
            form.reset();
        }
    }, [template]);

    const toggleLabel = (labelId: string) => {
        const current = form.data.label_ids;
        form.setData(
            'label_ids',
            current.includes(labelId)
                ? current.filter((id) => id !== labelId)
                : [...current, labelId],
        );
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (template) {
            form.patch(route('templates.update', template.id), {
                onSuccess: () => onClose(),
            });
            return;
        }
        form.post(route('templates.store'), {
            onSuccess: () => {
                onClose();
                form.reset();
            },
        });
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={(o) => {
                if (!o) onClose();
            }}
            title={template ? t('templatesPage.editTitle') : t('templatesPage.newTitle')}
            description={template ? t('templatesPage.editDescription') : t('templatesPage.newDescription')}
            submitLabel={template ? t('common.save') : t('common.create')}
            processing={form.processing}
            contentClassName="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
            onSubmit={submit}
        >
            <div className="grid gap-2">
                <Label htmlFor={template ? 'edit-template-name' : 'new-template-name'}>{t('common.name')}</Label>
                <Input
                    id={template ? 'edit-template-name' : 'new-template-name'}
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                    required
                    aria-invalid={form.errors.name ? true : undefined}
                />
                {form.errors.name ? (
                    <p className="text-sm text-destructive">{form.errors.name}</p>
                ) : null}
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label>{t('templatesPage.defaultPriority')}</Label>
                    <PrioritySelect
                        value={form.data.priority}
                        onValueChange={(priority) => form.setData('priority', priority)}
                    />
                </div>
                <div className="grid gap-2">
                    <Label>{t('templatesPage.defaultLabels')}</Label>
                    <LabelPicker
                        labels={labels}
                        selectedIds={form.data.label_ids}
                        onToggle={toggleLabel}
                        idPrefix={template ? 'edit-template-label' : 'new-template-label'}
                    />
                </div>
            </div>
            <div className="grid gap-2">
                <Label>{t('templatesPage.defaultDescription')}</Label>
                <Suspense
                    fallback={
                        <div className="min-h-48 animate-pulse rounded-lg border bg-muted/40" aria-hidden="true" />
                    }
                >
                    <MarkdownEditor
                        value={form.data.description}
                        onChange={(markdown) => form.setData('description', markdown)}
                    />
                </Suspense>
            </div>
        </FormDialog>
    );
}
