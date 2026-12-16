import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Search } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { TrashedPage } from '../trash-types';
import { TrashTableRow } from './trash-table-row';

type TrashTableProps = {
    pages: TrashedPage[];
    onRestore: (page: TrashedPage) => void;
    onForceDelete: (page: TrashedPage) => void;
};

/** Trashed pages table behind a client-side title filter. */
export function TrashTable({ pages, onRestore, onForceDelete }: TrashTableProps) {
    const { t } = useTranslation();

    const [search, setSearch] = useState('');

    // Client-side title filter: the retention is 30 days, the list stays short.
    const visiblePages = search.trim() === ''
        ? pages
        : pages.filter((page) => page.title.toLowerCase().includes(search.trim().toLowerCase()));

    return (
        <>
            <div className="relative mb-3">
                <Search
                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden
                />
                <Input
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder={t('knowledge.trash.searchPlaceholder')}
                    aria-label={t('knowledge.trash.searchPlaceholder')}
                    data-test="trash-search"
                    className="pl-9"
                />
            </div>
            {visiblePages.length === 0 ? (
                <div className="flex flex-col items-center justify-center rounded-xl border border-dashed px-4 py-12 text-center">
                    <Search className="size-8 text-muted-foreground/50" aria-hidden />
                    <p className="mt-3 font-medium">{t('knowledge.trash.searchNoResults')}</p>
                </div>
            ) : (
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('knowledge.trash.columnTitle')}</TableHead>
                            <TableHead>{t('knowledge.trash.columnProject')}</TableHead>
                            <TableHead>{t('knowledge.trash.columnDeletedBy')}</TableHead>
                            <TableHead>{t('knowledge.trash.columnDeletedAt')}</TableHead>
                            <TableHead>{t('knowledge.trash.columnPurge')}</TableHead>
                            <TableHead>{t('knowledge.trash.columnReason')}</TableHead>
                            <TableHead className="w-0 text-right">
                                {t('knowledge.trash.columnActions')}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {visiblePages.map((page) => (
                            <TrashTableRow
                                key={page.id}
                                page={page}
                                onRestore={onRestore}
                                onForceDelete={onForceDelete}
                            />
                        ))}
                    </TableBody>
                </Table>
            )}
        </>
    );
}
