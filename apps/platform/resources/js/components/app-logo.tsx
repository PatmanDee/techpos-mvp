import { usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';

/**
 * The full TechPOS wordmark. Its blue text is too dark on the dark theme, so
 * there it shows in white.
 */
export default function AppLogo({ className }: { className?: string }) {
    const { name } = usePage().props;

    return (
        <img
            src="/techposlogo-transparent.png"
            alt={name}
            className={cn(
                'object-contain dark:brightness-0 dark:invert',
                className,
            )}
        />
    );
}
