import { Link, usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

/**
 * Sign-in, sign-up and recovery pages: one card on the grey page, with two
 * quiet shapes behind it on wider screens (after the Sneat auth pages).
 */
export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { name } = usePage().props;

    return (
        <div className="flex min-h-svh items-center justify-center bg-background p-4 sm:p-10">
            <div className="relative w-full max-w-[28.75rem]">
                <DotGrid className="absolute -top-14 -right-10 hidden size-37 text-primary sm:block" />
                <div className="absolute -bottom-18 -left-12 hidden size-60 rounded-[2.5rem] border-2 border-primary/25 sm:block" />

                <div className="relative z-10 flex flex-col gap-6 rounded-lg bg-card p-6 shadow-card sm:p-12">
                    <Link
                        href={home()}
                        className="flex items-center justify-center gap-2.5"
                    >
                        <AppLogoIcon className="size-8 fill-current text-primary" />
                        <span className="text-[1.625rem] font-bold tracking-tight">
                            {name}
                        </span>
                    </Link>

                    <div className="space-y-1.5">
                        <h1 className="text-2xl font-medium">{title}</h1>
                        {description && (
                            <p className="text-[0.9375rem] text-muted-foreground">
                                {description}
                            </p>
                        )}
                    </div>

                    {children}
                </div>
            </div>
        </div>
    );
}

function DotGrid({ className }: { className?: string }) {
    return (
        <svg
            className={className}
            viewBox="0 0 148 148"
            fill="currentColor"
            aria-hidden="true"
        >
            <defs>
                <pattern
                    id="auth-dots"
                    width="24.4"
                    height="24.4"
                    patternUnits="userSpaceOnUse"
                >
                    <circle cx="2" cy="2" r="2" opacity="0.35" />
                </pattern>
            </defs>
            <rect width="148" height="148" fill="url(#auth-dots)" />
        </svg>
    );
}
