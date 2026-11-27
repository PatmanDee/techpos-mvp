import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { NamedList } from '@/components/named-list';
import { useTrans } from '@/hooks/use-trans';
import levelRoutes, { index } from '@/routes/business/price-levels';

type Level = {
    id: string;
    key: string | null;
    name: string;
    archived: boolean;
};

/** PRD-09, ADR 0017: Retail, Wholesale and custom price levels. */
export default function PriceLevels({ levels }: { levels: Level[] }) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.price_levels.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.price_levels.title')}
                    description={t('backoffice.price_levels.description')}
                />
                <NamedList
                    items={levels.map((level) => ({
                        ...level,
                        note:
                            level.key !== null
                                ? t('backoffice.price_levels.built_in')
                                : null,
                        locked: level.key === 'retail',
                    }))}
                    storeUrl={levelRoutes.store.url()}
                    updateUrl={(id) => levelRoutes.update.url(id)}
                    archiveUrl={(id) => levelRoutes.archive.url(id)}
                    errorKey="level"
                    labels={{
                        add: t('backoffice.price_levels.add'),
                        name: t('backoffice.price_levels.name'),
                        editTitle: t('backoffice.price_levels.edit_title'),
                        archived: t('backoffice.price_levels.archived'),
                        archiveTitle: (name) =>
                            t('backoffice.price_levels.archive_title', {
                                name,
                            }),
                        archiveDescription: t(
                            'backoffice.price_levels.archive_description',
                        ),
                        none: t('backoffice.products.none'),
                    }}
                />
            </div>
        </>
    );
}

PriceLevels.layout = {
    breadcrumbs: [{ title: 'backoffice.price_levels.title', href: index() }],
};
