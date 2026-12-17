import { usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    BadgeCheck,
    Banknote,
    BookOpen,
    Building2,
    CalendarClock,
    ClipboardCheck,
    ClipboardList,
    Coins,
    CreditCard,
    FolderTree,
    History,
    LayoutGrid,
    List,
    MessageCircle,
    PackagePlus,
    PackageSearch,
    Plus,
    ReceiptText,
    Send,
    Settings,
    ShieldCheck,
    SlidersHorizontal,
    Smartphone,
    Store,
    Tags,
    TrendingUp,
    Truck,
    Upload,
    UserPlus,
    UserRound,
    Users,
    UsersRound,
    Wallet,
} from 'lucide-react';
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { dashboard } from '@/routes';
import {
    activity as activityPage,
    plan,
    profit as profitPage,
} from '@/routes/business';
import { index as categories } from '@/routes/business/categories';
import { index as currencies } from '@/routes/business/currencies';
import { index as customerGroups } from '@/routes/business/customer-groups';
import { index as messages } from '@/routes/business/messages';
import { index as creditBook } from '@/routes/business/credit-book';
import { index as shiftsPage } from '@/routes/business/shifts';
import { index as storeCredit } from '@/routes/business/store-credit';
import {
    create as addCustomer,
    index as customers,
} from '@/routes/business/customers';
import { edit as businessDetails } from '@/routes/business/details';
import { index as devices } from '@/routes/business/devices';
import { index as employees } from '@/routes/business/employees';
import { index as expenses } from '@/routes/business/expenses';
import { index as exchangeRates } from '@/routes/business/exchange-rates';
import { index as paymentChecks } from '@/routes/business/payment-checks';
import { index as paymentMethods } from '@/routes/business/payment-methods';
import { index as priceLevels } from '@/routes/business/price-levels';
import {
    create as newProduct,
    index as products,
} from '@/routes/business/products';
import { index as productImport } from '@/routes/business/products/import';
import { index as roles } from '@/routes/business/roles';
import { index as shops } from '@/routes/business/shops';
import { index as stockLevels } from '@/routes/business/stock';
import {
    create as adjustStock,
    index as adjustments,
} from '@/routes/business/stock/adjustments';
import { index as stockCounts } from '@/routes/business/stock/counts';
import { index as supplierOrders } from '@/routes/business/stock/orders';
import {
    create as receiveStock,
    index as goodsReceived,
} from '@/routes/business/stock/receipts';
import { index as suppliers } from '@/routes/business/suppliers';
import type { NavItem } from '@/types';
import { navBadge } from '@/lib/nav-badge';

type Entry = NavItem & {
    /** The permission the page needs, or a list of which any one will do. */
    permission: string | string[];
    /**
     * The modules the page needs, any one of them (ADR 0016); Core pages
     * need none.
     */
    modules?: string[];
};

/** Who may see stock: anyone who works with stock or products, or reads reports (ADR 0027). */
const STOCK_VIEWERS = [
    'stock.adjust',
    'stock.count',
    'stock.receive',
    'catalogue.manage',
    'reports.view',
];

/** The catalogue serves both the till and stock (ADR 0017). */
const CATALOGUE_MODULES = ['selling', 'inventory'];

export type BusinessNavigation = {
    /** Top-level links: the dashboard, and Settings when any tab is open to the person. */
    main: NavItem[];
    /** Till shifts and their cash-ups (ADR 0034). */
    sales: NavItem[];
    products: NavItem[];
    /** Stock levels and adjustments (ADR 0027): the Inventory module. */
    stock: NavItem[];
    /** Customers and their groups (ADR 0031). */
    customers: NavItem[];
    /** Profit and expenses (ADR 0035): the Insights module. */
    insights: NavItem[];
    staff: NavItem[];
    shops: NavItem[];
    /** The Settings page's tabs (ADR 0024). */
    settings: NavItem[];
    /** Who did what, and when (LPV-03): for people with "View activity". */
    activity: NavItem[];
};

/**
 * The back-office navigation (ADR 0014, ADR 0024), showing only the pages
 * the person may open in the current business and the modules its plan
 * includes (ADR 0016). The server checks again on every request.
 */
export function useBusinessNavigation(): BusinessNavigation {
    const { t } = useTrans();
    const { can } = usePermissions();
    const { auth, navCounts } = usePage().props;

    const visible = (entries: Entry[]): NavItem[] =>
        entries
            .filter(
                (item) =>
                    (Array.isArray(item.permission)
                        ? item.permission.some((permission) => can(permission))
                        : can(item.permission)) &&
                    (item.modules === undefined ||
                        item.modules.some((module) =>
                            auth.modules.includes(module),
                        )),
            )
            .map(
                ({ permission: _permission, modules: _modules, ...item }) =>
                    item,
            );

    const catalogue = (
        title: string,
        href: NavItem['href'],
        icon: NavItem['icon'],
    ): Entry => ({
        title,
        href,
        icon,
        permission: 'catalogue.manage',
        modules: CATALOGUE_MODULES,
    });

    const settings = visible([
        {
            title: t('backoffice.nav.business'),
            href: businessDetails(),
            icon: Building2,
            permission: 'settings.manage',
        },
        {
            title: t('backoffice.nav.currencies'),
            href: currencies(),
            icon: Coins,
            permission: 'settings.manage',
        },
        {
            title: t('backoffice.nav.exchange_rates'),
            href: exchangeRates(),
            icon: ArrowLeftRight,
            permission: 'rates.manage',
            modules: ['selling'],
        },
        {
            title: t('backoffice.nav.payment_methods'),
            href: paymentMethods(),
            icon: CreditCard,
            permission: 'payments.manage',
            modules: ['selling'],
        },
        {
            title: t('backoffice.nav.plan'),
            href: plan(),
            icon: BadgeCheck,
            permission: 'billing.manage',
        },
    ]);

    return {
        main: [
            {
                title: t('backoffice.nav.dashboard'),
                href: dashboard(),
                icon: LayoutGrid,
            },
            ...(settings.length > 0
                ? [
                      {
                          title: t('backoffice.nav.settings'),
                          href: settings[0].href,
                          icon: Settings,
                          matches: settings.map((tab) => tab.href),
                      },
                  ]
                : []),
        ],
        // SHF-07, ADR 0034: till shifts and their cash-ups.
        sales: visible([
            {
                title: t('backoffice.nav.shifts'),
                href: shiftsPage(),
                icon: CalendarClock,
                permission: 'reports.view',
            },
            // PAY-11, ADR 0036: behind the PaymentChecks feature.
            ...(auth.features.includes('payment_checks')
                ? [
                      {
                          title: t('backoffice.nav.payment_checks'),
                          href: paymentChecks(),
                          icon: BadgeCheck,
                          permission: 'payments.reconcile',
                          modules: ['payments'],
                      },
                  ]
                : []),
        ]),
        products: visible([
            catalogue(t('backoffice.nav.all_products'), products(), List),
            catalogue(t('backoffice.nav.add_product'), newProduct(), Plus),
            catalogue(t('backoffice.nav.import'), productImport(), Upload),
            catalogue(t('backoffice.nav.categories'), categories(), FolderTree),
            catalogue(t('backoffice.nav.price_levels'), priceLevels(), Tags),
        ]),
        stock: visible([
            {
                title: t('backoffice.nav.stock_levels'),
                href: stockLevels(),
                icon: PackageSearch,
                badge: navBadge(navCounts?.stock_attention, (count) =>
                    t('backoffice.nav.badge_stock', { count }),
                ),
                permission: STOCK_VIEWERS,
                modules: ['inventory'],
            },
            {
                title: t('backoffice.nav.adjust_stock'),
                href: adjustStock(),
                icon: SlidersHorizontal,
                permission: ['stock.adjust'],
                modules: ['inventory'],
            },
            {
                title: t('backoffice.nav.adjustments'),
                href: adjustments(),
                icon: ClipboardList,
                permission: STOCK_VIEWERS,
                modules: ['inventory'],
            },
            {
                title: t('backoffice.nav.stock_counts'),
                href: stockCounts(),
                icon: ClipboardCheck,
                permission: STOCK_VIEWERS,
                modules: ['inventory'],
            },
            {
                title: t('backoffice.nav.receive_stock'),
                href: receiveStock(),
                icon: PackagePlus,
                permission: ['stock.receive'],
                modules: ['inventory'],
            },
            {
                title: t('backoffice.nav.goods_received'),
                href: goodsReceived(),
                icon: ReceiptText,
                permission: STOCK_VIEWERS,
                modules: ['inventory'],
            },
            {
                title: t('backoffice.nav.supplier_orders'),
                href: supplierOrders(),
                icon: Send,
                permission: STOCK_VIEWERS,
                modules: ['inventory'],
            },
            {
                title: t('backoffice.nav.suppliers'),
                href: suppliers(),
                icon: Truck,
                permission: ['stock.receive', 'catalogue.manage'],
                modules: ['inventory'],
            },
        ]),
        customers: visible([
            {
                title: t('backoffice.nav.all_customers'),
                href: customers(),
                icon: UserRound,
                permission: 'customers.manage',
            },
            {
                title: t('backoffice.nav.add_customer'),
                href: addCustomer(),
                icon: UserPlus,
                permission: 'customers.manage',
            },
            {
                title: t('backoffice.nav.customer_groups'),
                href: customerGroups(),
                icon: UsersRound,
                permission: 'customers.manage',
            },
            // WAL-05, ADR 0032: the store credit liability report.
            {
                title: t('backoffice.nav.store_credit'),
                href: storeCredit(),
                icon: Wallet,
                permission: ['customers.manage', 'reports.view'],
            },
            // CRD-06, ADR 0033 part 7: what customers owe on account, by age.
            {
                title: t('backoffice.nav.credit_book'),
                href: creditBook(),
                icon: BookOpen,
                permission: ['customers.manage', 'reports.view'],
            },
            // NOT-05, ADR 0032 part 9: messages sent to customers, per month.
            {
                title: t('backoffice.nav.messages'),
                href: messages(),
                icon: MessageCircle,
                permission: 'reports.view',
            },
        ]),
        // EXP-01, EXP-03, ADR 0035. Profit shows costs as well as sales, so
        // it takes both rights; `permission` alone means any one of them.
        insights: visible([
            ...(can('costs.view')
                ? [
                      {
                          title: t('backoffice.nav.profit'),
                          href: profitPage(),
                          icon: TrendingUp,
                          permission: 'reports.view',
                          modules: ['insights'],
                      },
                  ]
                : []),
            {
                title: t('backoffice.nav.expenses'),
                href: expenses(),
                icon: Banknote,
                permission: ['expenses.manage', 'reports.view'],
                modules: ['insights'],
            },
        ]),
        staff: visible([
            {
                title: t('backoffice.nav.employees'),
                href: employees(),
                icon: Users,
                permission: 'employees.manage',
                badge: navBadge(navCounts?.employees_without_pin, (count) =>
                    t('backoffice.nav.badge_no_pin', { count }),
                ),
            },
            {
                title: t('backoffice.nav.roles'),
                href: roles(),
                icon: ShieldCheck,
                permission: 'employees.manage',
            },
        ]),
        shops: visible([
            {
                title: t('backoffice.nav.shops'),
                href: shops(),
                icon: Store,
                permission: 'settings.manage',
            },
            {
                title: t('backoffice.nav.devices'),
                href: devices(),
                icon: Smartphone,
                permission: 'devices.manage',
                badge: navBadge(navCounts?.devices_not_synced, (count) =>
                    t('backoffice.nav.badge_not_synced', { count }),
                ),
            },
        ]),
        settings,
        activity: visible([
            {
                title: t('backoffice.nav.activity'),
                href: activityPage(),
                icon: History,
                permission: 'activity.view',
            },
        ]),
    };
}
