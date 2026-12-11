import { cn } from '@/lib/utils';

/**
 * The ZimOrbit planet mark, for small spaces (collapsed sidebar), with a cut
 * for each theme on a transparent background (public/logo). The caller's
 * classes size the box; the mark keeps its shape inside it.
 */
export default function AppLogoIcon({ className }: { className?: string }) {
    const img = 'size-full object-contain';

    return (
        <span className={cn('block', className)}>
            <img
                src="/logo/zimorbit-mark-light-192.webp"
                alt=""
                className={cn(img, 'dark:hidden')}
            />
            <img
                src="/logo/zimorbit-mark-dark-192.webp"
                alt=""
                className={cn(img, 'hidden dark:block')}
            />
        </span>
    );
}
