import { Head } from '@inertiajs/react';
import { FolderTree } from 'lucide-react';
import type { Pagination } from '@/components/data-table';
import Heading from '@/components/heading';
import { NamedList } from '@/components/named-list';
import { useTrans } from '@/hooks/use-trans';
import categoryRoutes, { index } from '@/routes/business/categories';

type Category = {
    id: string;
    name: string;
    products: number;
    archived: boolean;
};

/** PRD-01, ADR 0017: product categories. */
export default function Categories({
    categories,
    pagination,
}: {
    categories: Category[];
    pagination: Pagination;
}) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.categories.title')} />

            <div className="space-y-6">
                <Heading
                    title={t('backoffice.categories.title')}
                    description={t('backoffice.categories.description')}
                />
                <NamedList
                    items={categories.map((category) => ({
                        ...category,
                        note: t('backoffice.categories.products', {
                            count: category.products,
                        }),
                    }))}
                    pagination={pagination}
                    storeUrl={categoryRoutes.store.url()}
                    updateUrl={(id) => categoryRoutes.update.url(id)}
                    archiveUrl={(id) => categoryRoutes.archive.url(id)}
                    errorKey="category"
                    icon={FolderTree}
                    labels={{
                        add: t('backoffice.categories.add'),
                        name: t('backoffice.categories.name'),
                        editTitle: t('backoffice.categories.edit_title'),
                        archived: t('backoffice.categories.archived'),
                        archiveTitle: (name) =>
                            t('backoffice.categories.archive_title', { name }),
                        archiveDescription: t(
                            'backoffice.categories.archive_description',
                        ),
                        none: t('backoffice.categories.none'),
                        noneHint: t('backoffice.categories.none_hint'),
                        dialogHint: t('backoffice.categories.dialog_hint'),
                    }}
                />
            </div>
        </>
    );
}

Categories.layout = {
    breadcrumbs: [{ title: 'backoffice.categories.title', href: index() }],
};
