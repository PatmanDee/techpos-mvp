import { Archive, SquarePen } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import { RowMenu } from '@/components/data-table';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTrans } from '@/hooks/use-trans';

type Controlled = { open: boolean; onOpenChange: (open: boolean) => void };

/**
 * A row's "⋮" menu with Edit and Archive (ADR 0024), so rows carry one
 * button instead of several. `edit` renders the edit dialog, opened from
 * the menu; `archive` asks before it posts. Either may be left out.
 */
export function RowActions({
    label,
    test,
    edit,
    editLabel,
    archive,
    children,
}: {
    /** What the menu is for, for screen readers: "More actions for X". */
    label: string;
    test?: string;
    edit?: (dialog: Controlled) => ReactNode;
    /** Defaults to "Edit"; "Rename" for things that only have a name. */
    editLabel?: string;
    archive?: {
        url: string;
        errorKey: string;
        title: string;
        description: string;
        test?: string;
    };
    /** More items, after Edit and before Archive. */
    children?: ReactNode;
}) {
    const { t } = useTrans();
    const [editing, setEditing] = useState(false);
    const [archiving, setArchiving] = useState(false);

    return (
        <>
            <RowMenu label={label} test={test}>
                {edit && (
                    <DropdownMenuItem onSelect={() => setEditing(true)}>
                        <SquarePen />
                        {editLabel ?? t('backoffice.common.edit')}
                    </DropdownMenuItem>
                )}
                {children}
                {archive && (
                    <DropdownMenuItem
                        variant="destructive"
                        onSelect={() => setArchiving(true)}
                    >
                        <Archive />
                        {t('backoffice.common.archive')}
                    </DropdownMenuItem>
                )}
            </RowMenu>
            {edit?.({ open: editing, onOpenChange: setEditing })}
            {archive && (
                <ConfirmAction
                    url={archive.url}
                    open={archiving}
                    onOpenChange={setArchiving}
                    errorKey={archive.errorKey}
                    title={archive.title}
                    description={archive.description}
                    confirmLabel={t('backoffice.common.archive')}
                    test={archive.test}
                />
            )}
        </>
    );
}
