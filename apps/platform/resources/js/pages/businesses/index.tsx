import { Head, Link, router } from '@inertiajs/react';
import { Check, Plus, Store } from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/businesses';
import { update } from '@/routes/current-business';
import { create } from '@/routes/onboarding';

type BusinessOption = {
    id: string;
    name: string;
    trading_name: string | null;
    role: string;
};

type Props = {
    businesses: BusinessOption[];
    currentBusinessId: string | null;
};

export default function Businesses({ businesses, currentBusinessId }: Props) {
    const open = (id: string): void => {
        router.put(update.url(), { business_id: id });
    };

    return (
        <>
            <Head title="Your businesses" />

            <div className="mx-auto w-full max-w-2xl space-y-6 p-4">
                <Heading
                    title="Your businesses"
                    description="Choose the business you want to work in"
                />

                <ul className="space-y-3">
                    {businesses.map((business) => (
                        <li
                            key={business.id}
                            className="flex items-center justify-between gap-4 rounded-xl border p-4"
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <Store className="size-5 shrink-0 text-muted-foreground" />
                                <div className="min-w-0">
                                    <p className="truncate font-medium">
                                        {business.trading_name ?? business.name}
                                    </p>
                                    <p className="truncate text-sm text-muted-foreground">
                                        {business.role}
                                    </p>
                                </div>
                            </div>

                            {business.id === currentBusinessId ? (
                                <Badge variant="secondary">
                                    <Check className="size-3" />
                                    Current
                                </Badge>
                            ) : (
                                <Button
                                    variant="outline"
                                    onClick={() => open(business.id)}
                                    data-test="open-business-button"
                                >
                                    Open
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>

                <Button variant="ghost" asChild>
                    <Link href={create()}>
                        <Plus />
                        Add another business
                    </Link>
                </Button>
            </div>
        </>
    );
}

Businesses.layout = {
    breadcrumbs: [
        {
            title: 'Your businesses',
            href: index(),
        },
    ],
};
