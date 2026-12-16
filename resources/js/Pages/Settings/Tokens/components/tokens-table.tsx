import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { formatDate } from '@/lib/format-date';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { TokenRow } from '../tokens-types';

type TokensTableProps = {
    tokens: TokenRow[];
};

/** API tokens table: name, creation date, last use and the revoke action
 *  kept behind the browser confirmation. */
export function TokensTable({ tokens }: TokensTableProps) {
    const { t } = useTranslation();

    const revoke = (token: TokenRow) => {
        if (!window.confirm(t('tokensPage.revokeConfirm', { name: token.name }))) return;
        router.delete(route('tokens.destroy', token.id));
    };

    return (
        <div className="overflow-hidden rounded-xl border bg-card">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('common.name')}</TableHead>
                        <TableHead>{t('tokensPage.columnCreated')}</TableHead>
                        <TableHead>{t('tokensPage.columnLastUsed')}</TableHead>
                        <TableHead className="w-16" />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {tokens.length === 0 ? (
                        <TableRow>
                            <TableCell colSpan={4} className="text-muted-foreground">
                                {t('tokensPage.noTokens')}
                            </TableCell>
                        </TableRow>
                    ) : null}
                    {tokens.map((token) => (
                        <TableRow key={token.id}>
                            <TableCell className="font-medium">{token.name}</TableCell>
                            <TableCell className="font-mono text-xs text-muted-foreground tabular-nums">
                                {formatDate(token.createdAt)}
                            </TableCell>
                            <TableCell className="font-mono text-xs text-muted-foreground tabular-nums">
                                {formatDate(token.lastUsedAt ?? null)}
                            </TableCell>
                            <TableCell className="text-right">
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                    onClick={() => revoke(token)}
                                >
                                    {t('tokensPage.revoke')}
                                </Button>
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}
