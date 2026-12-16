import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

type GeneralSettingsFormProps = {
    /** Saved value of the flag, served by the general settings responder. */
    parentsAsContainers: boolean;
    /** Only owners may flip the flag; members see it read-only. */
    isOwner: boolean;
};

/** The single toggle card of the general settings section. It saves on
 *  change — there is no submit button — and the checkbox stays bound to the
 *  served prop so it always reflects the persisted state. */
export function GeneralSettingsForm({ parentsAsContainers, isOwner }: GeneralSettingsFormProps) {
    const { t } = useTranslation();
    const form = useForm({
        parents_as_containers: parentsAsContainers,
    });

    // Each change saves immediately: the flipped value rides the update
    // route with the scroll preserved, like the original inline toggle.
    const toggle = (checked: boolean) => {
        form.setData('parents_as_containers', checked);
        form.patch(route('settings.general.update'), { preserveScroll: true });
    };

    return (
        <div className="grid gap-2 rounded-xl border bg-card p-5" data-test="parents-as-containers-card">
            <div className="flex items-center gap-2">
                <Checkbox
                    id="parents-as-containers"
                    data-test="parents-as-containers-toggle"
                    aria-label={t('settings.parentsAsContainersLabel')}
                    checked={parentsAsContainers}
                    disabled={!isOwner}
                    onCheckedChange={(checked) => toggle(checked === true)}
                />
                <Label htmlFor="parents-as-containers" className="text-sm font-normal">
                    {t('settings.parentsAsContainersLabel')}
                </Label>
            </div>
            <p className="text-sm text-muted-foreground">{t('settings.parentsAsContainersHint')}</p>
            {form.errors.parents_as_containers ? (
                <p className="text-sm text-destructive">{form.errors.parents_as_containers}</p>
            ) : null}
        </div>
    );
}
