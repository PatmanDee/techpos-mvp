/**
 * Every user-facing string (CLAUDE.md). English only for now; Shona and
 * Ndebele are Phase 2.
 */
const en = {
    'app.title': 'Techpos',
    'register.title': 'Register this phone',
    'register.intro':
        'An owner or manager signs this phone in once. After that, staff unlock it with their PIN.',
    'register.server': 'Server address',
    'register.phone': 'Phone number',
    'register.password': 'Password',
    'register.continue': 'Continue',
    'register.business': 'Business',
    'register.store': 'Shop',
    'register.deviceName': 'Name for this phone',
    'register.code.authenticator': 'Code from your authenticator app',
    'register.code.phone': 'Code sent to your phone',
    'register.sendCode': 'Send me a code',
    'register.submit': 'Register phone',
    'register.noBusiness':
        'You cannot register phones for any business. Ask the owner.',
    'unlock.title': 'Enter your PIN',
    'unlock.wrong': 'Wrong PIN.',
    'unlock.waiting':
        'Waiting for staff PINs to download. Connect to the internet once.',
    'unlock.lockedFor': 'Too many tries. Wait {seconds} seconds.',
    'sell.title': 'New sale',
    'sell.item': 'Item',
    'sell.price': 'Price (USD)',
    'sell.quantity': 'Quantity',
    'sell.total': 'Total',
    'sell.pay': 'Payment',
    'sell.tender': 'Cash received',
    'sell.addTender': 'Add cash',
    'sell.remaining': 'Still to pay',
    'sell.changeDue': 'Change due',
    'sell.changeIn': 'Give change in',
    'sell.complete': 'Complete sale',
    'sell.saved': 'Sale {receipt} saved in {ms} ms.',
    'sales.title': 'Sales on this phone and others',
    'sales.empty': 'No sales yet.',
    'sales.pending': 'waiting to upload',
    'metrics.title': 'Spike measurements',
    'settings.title': 'Shop rates (1 USD =)',
    'settings.save': 'Save rates',
    'common.lock': 'Lock',
    'tabs.sell': 'Sell',
    'tabs.sales': 'Sales',
    'tabs.rates': 'Rates',
    'sales.thisPhone': 'this phone',
    'sales.otherPhone': 'other phone',
    'unlock.pin': 'PIN',
    'unlock.ok': 'Unlock',
    'sell.vat': 'VAT included: {amount}',
    'settings.saved': 'Saved',
    'common.back': 'Back',
    'common.error': 'Something went wrong: {message}',
    'sync.online': 'Online',
    'sync.offline': 'Offline',
    'sync.queue': '{count} waiting to upload',
} as const;

export type MessageKey = keyof typeof en;

export function t(
    key: MessageKey,
    replace: Record<string, string | number> = {},
): string {
    return Object.entries(replace).reduce<string>(
        (text, [name, value]) => text.replace(`{${name}}`, String(value)),
        en[key],
    );
}
