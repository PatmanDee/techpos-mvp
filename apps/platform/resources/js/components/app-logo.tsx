import { usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';

/**
 * The full ZimOrbit Point of Sale wordmark, with a cut for each theme on a
 * transparent background (public/logo). The 200px-tall files stay sharp up to
 * the 64px sign-in logo on 3x screens. The caller's classes size the wrapper;
 * the wordmark shrinks to fit when the space is narrower than its ratio.
 */
export default function AppLogo({ className }: { className?: string }) {
    const { name } = usePage().props;
    const img = 'h-full w-auto max-w-full object-contain';

    return (
        <span className={cn('flex min-w-0 items-center', className)}>
            <img
                src="/logo/zimorbit-pos-light-200.webp"
                alt={name}
                className={cn(img, 'dark:hidden')}
            />
            <img
                src="/logo/zimorbit-pos-dark-200.webp"
                alt={name}
                className={cn(img, 'hidden dark:block')}
            />
        </span>
    );
}
