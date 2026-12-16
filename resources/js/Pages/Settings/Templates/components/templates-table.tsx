import { PriorityBadge } from '@/components/issue-badges';
import { Badge } from '@/components/ui/badge';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { MoreHorizontal, Pencil, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { TemplateRow } from '../templates-types';

type TemplatesTableProps = {
    templates: TemplateRow[];
    isOwner: boolean;
    /** Opens the edit dialog pre-filled with the row. */
    onEdit: (template: TemplateRow) => void;
    /** Runs the confirmed delete for the row. */
    onDelete: (template: TemplateRow) => void;
};

/** Templates table: name, default priority, labels and the per-row
 *  edit / delete menu (owner only). */
export function TemplatesTable({ templates, isOwner, onEdit, onDelete }: TemplatesTableProps) {
    const { t } = useTranslation();

    return (
        <div className="overflow-hidden rounded-xl border bg-card">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('templatesPage.columnTemplate')}</TableHead>
                        <TableHead>{t('templatesPage.columnDefaultPriority')}</TableHead>
                        <TableHead>{t('templatesPage.columnLabels')}</TableHead>
                        {isOwner ? <TableHead className="w-16" /> : null}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {templates.map((template) => (
                        <TableRow key={template.id}>
                            <TableCell>
                                <span className="font-medium">{template.name}</span>
                                {template.description ? (
                                    <p className="line-clamp-1 text-sm text-muted-foreground">
                                        {template.description.split('\n')[0]}
                                    </p>
                                ) : null}
                            </TableCell>
                            <TableCell>
                                <PriorityBadge priority={template.priority ?? 'none'} />
                            </TableCell>
                            <TableCell>
                                <div className="flex gap-1">
                                    {template.labels.map((label) => (
                                        <Badge
                                            key={label.id}
                                            variant="outline"
                                            className="text-muted-foreground"
                                        >
                                            {label.name}
                                        </Badge>
                                    ))}
                                    {template.labels.length === 0 ? (
                                        <span className="text-muted-foreground">—</span>
                                    ) : null}
                                </div>
                            </TableCell>
                            {isOwner ? (
                                <TableCell className="text-right">
                                    <DropdownMenu>
                                        <DropdownMenuTrigger
                                            aria-label={t('templatesPage.templateAria', { name: template.name })}
                                            className="grid size-6.5 place-items-center rounded-md text-muted-foreground outline-none hover:bg-accent hover:text-foreground"
                                        >
                                            <MoreHorizontal className="size-4" aria-hidden />
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuGroup>
                                                <DropdownMenuItem onClick={() => onEdit(template)}>
                                                    <Pencil aria-hidden />
                                                    {t('projectMenu.edit')}
                                                </DropdownMenuItem>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem
                                                    variant="destructive"
                                                    onClick={() => onDelete(template)}
                                                >
                                                    <Trash2 aria-hidden />
                                                    {t('projectMenu.delete')}
                                                </DropdownMenuItem>
                                            </DropdownMenuGroup>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </TableCell>
                            ) : null}
                        </TableRow>
                    ))}
                    {templates.length === 0 ? (
                        <TableRow>
                            <TableCell colSpan={isOwner ? 4 : 3} className="py-6 text-center text-muted-foreground">
                                {t('templatesPage.noTemplates')}
                            </TableCell>
                        </TableRow>
                    ) : null}
                </TableBody>
            </Table>
        </div>
    );
}
