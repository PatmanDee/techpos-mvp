import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import illustration from '@/../images/sneat/error-illustration.png';
import { home as homeRoute } from '@/routes';

type Props = {
    status: number;
    title: string;
    message: string;
    home: string;
};

/**
 * 403, 404, 500 and 503 for the browser (Sneat misc page). Strings arrive as
 * props: a missing page never reaches the middleware that shares them.
 */
export default function ErrorPage({ status, title, message, home }: Props) {
    return (
        <>
            <Head title={title} />

            <main className="flex min-h-svh flex-col items-center justify-center bg-background px-4 py-10 text-center">
                <p className="text-[6rem] leading-none font-medium tracking-tight text-foreground sm:text-[8rem]">
                    {status}
                </p>
                <h1 className="mt-2 text-2xl font-medium">{title}</h1>
                <p className="mt-2 max-w-md text-[0.9375rem] text-muted-foreground">
                    {message}
                </p>

                <Button asChild className="mt-6">
                    <Link href={homeRoute()}>{home}</Link>
                </Button>

                {/* Sneat illustration (MIT, ThemeSelection): resources/images/sneat. */}
                <img
                    src={illustration}
                    alt=""
                    className="mt-10 w-full max-w-[22rem] sm:max-w-[31.25rem]"
                />
            </main>
        </>
    );
}
