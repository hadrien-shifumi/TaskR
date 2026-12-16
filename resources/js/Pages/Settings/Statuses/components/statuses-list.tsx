import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { reorderIds } from '../statuses-methods';
import type { StatusRow } from '../statuses-types';
import { StatusRowItem } from './status-row';

type StatusesListProps = {
    statuses: StatusRow[];
    isOwner: boolean;
    onEdit: (status: StatusRow) => void;
    onDelete: (status: StatusRow) => void;
};

/** Reorderable status list and its drag-and-drop hint note. */
export function StatusesList({ statuses, isOwner, onEdit, onDelete }: StatusesListProps) {
    const { t } = useTranslation();
    const [dragIndex, setDragIndex] = useState<number | null>(null);
    const [overIndex, setOverIndex] = useState<number | null>(null);

    const reorder = (ids: string[]) => {
        router.post(route('statuses.reorder'), { ids });
    };

    const dropOn = (index: number) => {
        if (dragIndex === null || dragIndex === index) {
            setDragIndex(null);
            setOverIndex(null);
            return;
        }
        const ids = reorderIds(statuses.map((s) => s.id), dragIndex, index);
        reorder(ids);
        setDragIndex(null);
        setOverIndex(null);
    };

    return (
        <>
            <div className="space-y-2">
                {statuses.map((status, index) => (
                    <StatusRowItem
                        key={status.id}
                        status={status}
                        isOwner={isOwner}
                        dragging={dragIndex === index}
                        over={overIndex === index && dragIndex !== null && dragIndex !== index}
                        onDragStart={() => setDragIndex(index)}
                        onDragEnd={() => {
                            setDragIndex(null);
                            setOverIndex(null);
                        }}
                        onDragOver={(e) => {
                            if (dragIndex === null) return;
                            e.preventDefault();
                            setOverIndex(index);
                        }}
                        onDrop={(e) => {
                            e.preventDefault();
                            dropOn(index);
                        }}
                        onEdit={() => onEdit(status)}
                        onDelete={() => onDelete(status)}
                    />
                ))}
            </div>

            <p className="mt-3.5 text-sm text-muted-foreground">
                {t('settings.statusesNote')}
            </p>
        </>
    );
}
