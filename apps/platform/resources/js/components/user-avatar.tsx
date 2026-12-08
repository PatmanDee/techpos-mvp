import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import { tintFor } from '@/lib/tint';
import { cn } from '@/lib/utils';
import type { User } from '@/types';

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
