import type { ImgHTMLAttributes } from 'react';
import { cn } from '@/lib/utils';

/** The TechPOS hexagon mark, for small spaces (collapsed sidebar). */
export default function AppLogoIcon({
    className,
    ...props
}: ImgHTMLAttributes<HTMLImageElement>) {
    return (
        <img
            src="/favicon-icons/android-chrome-192x192.png"
            alt=""
            className={cn('object-contain', className)}
            {...props}
        />
    );
}
