import type { ComponentType, ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * ADR 0024: what an empty list or card shows. It says what the thing is in
 * one or two short sentences and gives the next step as a button, so a new
 * owner is never left looking at "No items". `action` is that button (or
 * nothing, for people who may not add one). Sits inside a card, or inside
 * <EmptyRow> in a table.
 */
export function EmptyState({
    icon: Icon,
    title,
    description,
    action,
    tone = 'bg-primary/16 text-primary',
    className,
    test,
}: {
    icon: ComponentType<{ className?: string }>;
    title: string;
    description: string;
    action?: ReactNode;
    tone?: string;
    className?: string;
    test?: string;
}) {
    return (
        <div
            className={cn(
                'mx-auto flex max-w-md flex-col items-center gap-3 px-6 py-10 text-center',
                className,
            )}
            data-test={test ?? 'empty-state'}
        >
            <span
                aria-hidden="true"
                className={cn(
                    'flex size-12 items-center justify-center rounded-full',
                    tone,
                )}
            >
                <Icon className="size-6" />
            </span>
            <p className="text-base font-medium text-foreground">{title}</p>
            <p className="text-[0.9375rem] text-muted-foreground">
                {description}
            </p>
            {action && <div className="mt-2">{action}</div>}
        </div>
    );
}
