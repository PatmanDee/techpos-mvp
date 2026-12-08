import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';
import type { User } from '@/types';

/** Sneat's tinted avatar colours for people without a photo. */
const TINTS = [
    'bg-primary/16 text-primary',
    'bg-success/16 text-success',
    'bg-info/16 text-info',
    'bg-warning/16 text-warning',
    'bg-destructive/16 text-destructive-foreground',
];

/** The same person always gets the same colour, on every page and device. */
function tintFor(id: string): string {
    let hash = 0;

    for (const char of id) {
        hash = (hash * 31 + char.charCodeAt(0)) >>> 0;
    }

    return TINTS[hash % TINTS.length];
}

/**
 * A person's photo, or their initials on a soft tint when they have none.
 */
export function UserAvatar({
    user,
    className,
}: {
    user: Pick<User, 'id' | 'name' | 'avatar'>;
    className?: string;
}) {
    const getInitials = useInitials();

    return (
        <Avatar className={cn('size-[2.375rem]', className)}>
            {user.avatar ? (
                <AvatarImage src={user.avatar} alt={user.name} />
            ) : null}
            <AvatarFallback
                className={cn('text-[0.9375rem] font-medium', tintFor(user.id))}
            >
                {getInitials(user.name)}
            </AvatarFallback>
        </Avatar>
    );
}
