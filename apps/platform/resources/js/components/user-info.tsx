import { UserAvatar } from '@/components/user-avatar';
import type { User } from '@/types';

export function UserInfo({
    user,
    showPhone = false,
}: {
    user: User;
    showPhone?: boolean;
}) {
    return (
        <>
            <UserAvatar user={user} className="size-9" />
            <div className="grid flex-1 text-left text-sm leading-tight">
                <span className="truncate font-medium">{user.name}</span>
                {showPhone ? (
                    <span className="truncate text-xs text-muted-foreground">
                        {user.phone}
                    </span>
                ) : null}
            </div>
        </>
    );
}
