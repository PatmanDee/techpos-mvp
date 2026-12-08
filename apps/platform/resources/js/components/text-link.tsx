import { Link } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

type Props = ComponentProps<typeof Link>;

export default function TextLink({
    className = '',
    children,
    ...props
}: Props) {
    return (
        <Link
            className={cn(
                'text-primary underline-offset-4 transition-colors duration-200 ease-out hover:text-[var(--primary-hover)] hover:underline',
                className,
            )}
            {...props}
        >
            {children}
        </Link>
    );
}
