/**
 * English, the only language for now; Shona and Ndebele are Phase 2
 * (ADR 0025 section 8). Words shopkeepers use: Charge, Change, Still to pay.
 */
export const en = {
    'app.title': 'ZimOrbit',
    'common.back': 'Back',
    'common.cancel': 'Cancel',
    'common.close': 'Close',
    'common.done': 'Done',
    'common.error': 'Something went wrong: {message}',
    'common.lock': 'Lock',
    'common.loading': 'Opening…',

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

    'unlock.whoIsSelling': "Who's selling?",
    'unlock.enterPin': 'Enter your PIN',
    'unlock.pinFor': 'PIN for {name}',
    'unlock.wrong': 'Wrong PIN.',
    'unlock.triesLeft': 'Wrong PIN. {count} tries left.',
    'unlock.triesLeftOne': 'Wrong PIN. 1 try left.',
    'unlock.lockedFor': 'Too many tries. Wait {seconds} seconds.',
    'unlock.waiting':
        'Waiting for staff PINs to download. Connect to the internet once.',
    'unlock.otherPerson': 'Someone else',
    'unlock.delete': 'Delete',
    'keypad.point': 'Point',
    'brand.name': 'ZimOrbit',
    'unlock.checking': 'Checking…',

    'tabs.sell': 'Sell',
    'tabs.sales': 'Sales',
    'tabs.stock': 'Stock',
    'tabs.count': 'Count',
    'tabs.more': 'More',

    'header.lockHint': 'Lock or switch cashier',

    'sync.online': 'Online',
    'sync.offline': 'Offline',
    'sync.offlineWaiting': 'Offline · {count} sales to upload',
    'sync.offlineWaitingOne': 'Offline · 1 sale to upload',
    'sync.uploading': 'Uploading {count}…',
    'sync.uploadingNone': 'Uploading…',
    'sync.attention': 'Needs attention',
    'sync.detail.online': 'Everything is uploaded.',
    'sync.detail.lastUpload': 'Last upload {when}.',
    'sync.detail.offline':
        "Sales are saved on this phone and upload when you're back online.",
    'sync.detail.uploading': 'Sending sales to the server.',
    'sync.detail.attention':
        '{count} sales or stock changes were saved with a note from the server. Tell the owner or manager; each is kept as it was made.',
    'sync.detail.reason': 'Receipt {receipt}: {reason}',
    'sync.detail.adjustment': 'Stock adjustment, {when}: {reason}',
    'sync.detail.count': 'Stock count, {when}: {reason}',
    'sync.detail.ticket': 'Open ticket, {when}: {reason}',

    'sell.search': 'Search or scan',
    'sell.favourites': 'Favourites',
    'sell.all': 'All',
    'sell.noResults': 'Nothing matches "{query}".',
    'sell.emptyCatalogue':
        'No products on this till yet. Add them in the back office; they arrive when the till is online.',
    'sell.emptyCategory':
        'No items in {category} on this till yet. Products arrive when they are for sale and the till is online.',
    'sell.notSold': 'Not for sale in {currency}',
    'sell.typedPrice': 'Price at till',
    'sell.chooseVariant': 'Which one?',
    'sell.enterPrice': 'Price for {name}',
    'sell.add': 'Add',
    'sell.scan': 'Scan with the camera',

    'scan.unknown':
        'No product with barcode {code} on this till. A product added recently arrives when the till is online.',
    'scan.notForSale':
        'Barcode {code} is for a product that is not for sale on this till.',
    'scan.cannotSell':
        '{name} cannot be sold yet: this till has no price in {currency} or no VAT rate for it.',
    'scan.searchInstead': 'Search instead',
    'scan.choose': 'Which item is {code}?',
    'scan.chooseHint':
        'This barcode is on more than one item while the till catches up with the back office.',

    'camera.title': 'Scan with the camera',
    'camera.why':
        'ZimOrbit uses the camera only to scan barcodes. No photos are taken or saved.',
    'camera.allow': 'Allow camera',
    'camera.blocked':
        'The camera is turned off for ZimOrbit. Turn it on in Settings, under Permissions, then come back.',
    'camera.openSettings': 'Open Settings',
    'camera.needsUpdate':
        'This copy of the app cannot use the camera yet. A scanner or the search box still works.',
    'camera.hint': 'Point the camera at a barcode.',
    'camera.added': '{name} added',
    'camera.one': '1 scanned',
    'camera.many': '{count} scanned',
    'camera.lightOn': 'Turn the light on',
    'camera.lightOff': 'Turn the light off',
    'camera.done': 'Done',
    'sell.customAmount': '+ Amount',
    'sell.customAmountHint': 'Any amount',

    'amount.title': 'Custom amount',
    'amount.name': 'Name on the receipt',
    'amount.defaultName': 'Custom amount',
    'amount.vat': 'VAT',
    'amount.add': 'Add {amount}',

    'vat.standard': 'Standard {rate}%',
    'vat.zero_rated': 'Zero-rated',
    'vat.exempt': 'Exempt',

    'line.quantity': 'Quantity',
    'line.single': 'Single',
    'line.price': 'Price',
    'line.changePrice': 'Change price',
    'line.keepPrice': 'Use till price',
    'line.tillPrice': 'Till price {amount}',
    'line.discount': 'Discount',
    'line.percent': '%',
    'line.noDiscount': 'None',
    'line.discountOff': '{amount} off',
    'line.note': 'Note',
    'line.notePlaceholder': 'For example: no onions',
    'line.remove': 'Remove from cart',
    'line.save': 'Save',
    'line.addToCart': 'Add to cart',
    'line.total': 'Line total {amount}',

    'approve.title': 'Manager approval',
    'approve.discount': 'This discount is above your limit of {percent}%.',
    'approve.price': 'Changing a price needs a manager.',
    'approve.level': 'Selling at {level} prices needs a manager.',
    'approve.who': 'Who is approving?',
    'approve.pinFor': 'PIN for {name}',
    'approve.nobody':
        'Nobody on this till can approve this. The owner can give a manager a PIN and the right to approve.',
    'approve.wrong': 'Wrong PIN.',
    'approve.wait': 'Too many tries. Wait {seconds} seconds.',

    'cart.title': 'Cart',
    'cart.titleCount': 'Cart ({count})',
    'cart.empty': 'Tap a product to add it.',
    'cart.items': '{count} items',
    'cart.itemsOne': '1 item',
    'cart.total': 'Total',
    'cart.charge': 'Charge',
    'cart.inStock': '{quantity} in stock',
    'cart.clear': 'Clear',
    'cart.decrease': 'One less {name}',
    'cart.increase': 'One more {name}',
    'cart.remove': 'Remove {name}',
    'cart.perUnit': '{price} each',
    'cart.edit': 'Change {name}',
    'cart.wasPrice': 'Was {amount}',
    'cart.lineDiscount': '{what} off',
    'cart.discount': 'Discount',
    'cart.addDiscount': 'Add discount',
    'cart.cartDiscount': 'Discount ({what})',
    'cart.removeDiscount': 'Remove the discount',
    'cart.prices': 'Prices',
    'cart.discountTitle': 'Discount on the whole sale',
    'cart.apply': 'Apply',

    'pay.title': 'Payment',
    'pay.due': 'Amount due',
    'pay.remaining': 'Still to pay',
    'pay.change': 'Change',
    'pay.paid': 'Paid',
    'pay.total': 'Total {amount}',
    'pay.currency': 'Currency',
    'pay.method': 'Paid by',
    'pay.otherAmount': 'Other amount',
    'pay.hideKeypad': 'Hide keypad',
    'pay.add': 'Add',
    'pay.amountIn': 'Amount in {currency}',
    'pay.surcharge': '{method} adds {amount}',
    'pay.discount': '{method} takes off {amount}',
    'pay.includesDiscount': 'Includes discount {amount}',
    'pay.discountLine': '{method} discount',
    'pay.fee': 'Fee {amount}, paid by the shop',
    'pay.converted': '{amount} = {converted}',
    'pay.includesSurcharge': 'Includes surcharge {amount}',
    'pay.remove': 'Remove {what}',
    'pay.tooMuch':
        '{method} can take at most {amount}. Only cash can be more than the bill.',
    'pay.changeIn': 'Give change in',
    'pay.give': 'Give {amount}',
    'pay.splitChange': 'Split change',
    'pay.changeGiven': 'Given',
    // WAL-01, WAL-02, ADR 0032: store credit on the Pay screen.
    'pay.walletLeft': 'Store credit to spend: {amount} · as of {when}',
    'pay.walletNone': 'No store credit to spend in {currency}.',
    'pay.walletShort': 'Store credit has only {amount} to spend.',
    // CRD-01, CRD-02 (ADR 0033): selling on account.
    'pay.accountLeft': 'Can still go on account: {amount} · as of {when}',
    'pay.accountOver':
        'That takes {name} over their credit limit. A manager can approve it.',
    'pay.accountApprove': 'Approve going over the limit',
    'pay.accountApproved': 'Over the limit, approved by {name}',
    'pay.changeToWallet': 'Put the change on store credit',
    'pay.toWallet': "To {name}'s store credit: {amount}",
    'pay.changeInCash': 'Give the change in cash instead',
    'wallet.notSynced': 'not synced yet',
    'pay.badChange':
        'Change in {currency} must be in whole {smallest}, and no more than is owed.',
    'pay.surchargeLine': '{method} surcharge',
    'pay.noVatForSurcharge':
        'This till has no VAT rate for the surcharge yet. Connect to the internet once.',
    'pay.noMethods':
        'No payment methods on this till yet. Connect to the internet once.',
    'pay.reference.ecocash': 'EcoCash transaction ID',
    'pay.reference.onemoney': 'OneMoney transaction ID',
    'pay.reference.card': 'Card slip or approval code',
    'pay.reference.bank_transfer': 'Transfer reference',
    'pay.reference.other': 'Reference',
    'pay.referenceNeeded':
        'Type the {method} reference before completing the sale.',
    'pay.methodTakes': '{method}, takes {currencies}',
    'pay.complete': 'Complete sale',
    'pay.saving': 'Saving…',

    'method.cash': 'Cash',
    'method.card': 'Card',
    'method.bank_transfer': 'Bank transfer',
    'method.ecocash': 'EcoCash',
    'method.onemoney': 'OneMoney',
    'method.account': 'Account',
    'method.store_credit': 'Store credit',
    'method.exchange': 'Exchange credit',
    'method.other': 'Other',

    'done.title': 'Sale complete',
    'done.receipt': 'Receipt {receipt}',
    'done.change': 'Change to give',
    'done.noChange': 'No change',
    'done.paidWith': 'Paid with',
    'done.rate': '1 {base} = {rate} {currency}',
    'done.newSale': 'New sale',
    'done.print': 'Print receipt',
    'done.send': 'Send on WhatsApp',
    'done.comingSoon': 'Printing and sending come in a later update.',

    'sales.title': 'Sales',
    'sales.empty': 'No sales yet.',
    'sales.uploading': 'Uploading',
    'sales.attention': 'Needs attention',
    'sales.earlier': 'Show earlier sales',
    'sales.uploaded': 'Uploaded',
    'sales.pick': 'Choose a sale to see its receipt.',

    'receipt.title': 'Receipt {receipt}',
    'receipt.servedBy': 'Served by {name}',
    'receipt.items': 'Items',
    'receipt.quantity': '{quantity} × {price}',
    'receipt.subtotal': 'Subtotal',
    'receipt.discounts': 'Discounts',
    'receipt.vat': 'VAT {rate}%',
    'receipt.vatIncluded': 'Includes VAT {rate}%',
    'receipt.total': 'Total',
    'receipt.rounding': 'Rounding',
    'receipt.paid': 'Paid',
    'receipt.payment': 'Payment',
    'receipt.reference': 'Reference {reference}',
    'receipt.change': 'Change given',
    'receipt.noChange': 'No change',
    'receipt.attention':
        'The server saved this sale with a note. Tell the owner or manager; the sale stays as it was made.',
    'receipt.uploading':
        'Saved on this phone. It uploads when the till is online.',
    'receipt.reprint': 'Reprint',
    'receipt.resend': 'Send again',
    'receipt.later': 'Reprinting and sending come in a later update.',
    'receipt.missing': 'This sale is not on this phone.',
    'receipt.back': 'Back to sales',
    'receipt.refundedQuantity': '{quantity} × refunded',
    'receipt.payout': '{method} {amount}',
    'receipt.refund': 'Refund',
    'receipt.void': 'Void',
    'receipt.exchange': 'Exchange',
    'receipt.exchangeCredit': 'Exchange credit from {receipt}',
    'receipt.exchangedOn': 'Put towards {receipt}',
    'receipt.refunds': 'Refunds',
    'receipt.refundTitle': 'Refund {receipt}',
    'receipt.refundBy': '{when} by {name}',
    'receipt.refundedTotal': 'Refunded',
    'receipt.damaged': 'Damaged, not back in stock',
    'receipt.voided': 'Voided',
    'receipt.voidedBy': 'Voided {when}, approved by {name}',
    'receipt.voidedNoName': 'Voided {when}',
    'receipt.customer': 'Customer',
    'receipt.wallet': 'Store credit: {amount}',
    'receipt.accountOwed': 'Owed on account: {amount}',
    'receipt.accountInCredit': 'In credit on account: {amount}',
    'receipt.accountSettled': 'Account settled',
    'receipt.sendWhatsApp': 'Send on WhatsApp',
    'receipt.sendFailed': 'WhatsApp could not be opened on this device.',
    'receipt.sendNotLogged':
        'WhatsApp opened, but this till could not count the message. Your usage page may show one fewer.',
    'message.receiptHello':
        'Hello {name}. Your receipt {receipt} from {business}:',
    'receipt.customerTin': 'TIN {tin}',
    'receipt.customerVat': 'VAT {vat}',
    'receipt.voidedNote':
        'This sale was reversed. Its items went back to stock and its cash came out of the drawer.',

    'refund.title': 'Refund from {receipt}',
    'refund.wallet': 'Customer wallet',
    'refund.account': 'Customer account',
    'refund.walletCustomer': 'Whose store credit?',
    'refund.walletCustomerChange': 'Change',
    'refund.pick': 'Items to refund',
    'refund.left': '{left} of {sold} left to refund',
    'refund.none': 'Everything on this sale has been refunded.',
    'refund.less': 'One less',
    'refund.more': 'One more',
    'refund.damaged': 'Damaged',
    'refund.damagedHint': 'Damaged items do not go back to stock.',
    'refund.adjustments':
        'Card fees and method discounts come back in proportion.',
    'refund.total': 'To refund',
    'refund.next': 'Pay back {amount}',
    'refund.payBack': 'Pay back',
    'refund.owed': 'Still to pay back',
    'refund.done': 'Paid back',
    'refund.cash': 'Cash',
    'refund.give': 'Give {amount}',
    'refund.rate': 'At the sale rate: 1 {base} = {rate} {currency}',
    'refund.todayRate': "At today's rate: 1 {base} = {rate} {currency}",
    'refund.reason': 'Reason (optional)',
    'refund.complete': 'Complete refund',
    'refund.saved': 'Refund {receipt} saved',
    'refund.remove': 'Remove',
    'refund.approval': 'Refund of {amount}',
    'refund.problem': 'That refund could not be worked out: {reason}',
    'refund.rates': 'The exchange rates stored on this sale cannot be read.',
    'refund.blocked.voided': 'This sale was voided, so it cannot be refunded.',

    'exchange.title': 'Exchange from {receipt}',
    'exchange.pick': 'Items coming back',
    'exchange.next': 'Choose the new items ({amount} credit)',
    'exchange.clearsCart': 'The items now in the cart will be cleared.',
    'exchange.approval': 'Exchange: {amount} coming back',
    'exchange.banner': 'Exchange: {amount} credit from {receipt}',
    'exchange.cancel': 'Cancel exchange',
    'exchange.credit': 'Exchange credit',
    'exchange.covered': 'The credit pays for the new items. Pay back {amount}.',
    'exchange.even': 'The credit pays for the new items exactly.',
    'exchange.otherCurrency':
        'The new items are in another currency than the sale, so the credit cannot pay for them.',
    'exchange.complete': 'Complete exchange',
    'exchange.blocked.voided':
        'This sale was voided, so nothing on it can be exchanged.',
    'exchange.blocked.currency':
        'This sale was in another currency, so it cannot be exchanged on this till.',
    'exchange.blocked.nothing_left': 'Everything on this sale has come back.',

    'void.title': 'Void {receipt}',
    'void.explain':
        'A void reverses the whole sale. Give back what the customer paid:',
    'void.cash': 'Cash {amount}',
    'void.takeBack': 'Take back {amount} change',
    'void.electronic': '{method} {amount}: reverse it with the provider',
    'void.reason': 'Reason (optional)',
    'void.confirm': 'Void sale',
    'void.approval': 'Void of {receipt}',
    'void.saved': 'Sale voided',
    'void.blocked.voided': 'This sale is already voided.',
    'void.blocked.refunded':
        'Part of this sale was refunded. Refund the rest instead.',
    'void.blocked.other_device': 'Only the till that made a sale can void it.',
    'void.blocked.other_day':
        'A sale can only be voided on the day it was made. Refund it instead.',
    'void.blocked.exchange':
        'An exchange credit paid for this sale. Refund it instead.',

    'flag.no_lines': 'The sale arrived without any items.',
    'flag.totals_mismatch':
        'The server worked out a different total for the items.',
    'flag.conversion_mismatch':
        'A payment in another currency does not match its exchange rate.',
    'flag.rates_inconsistent':
        'The sale used two different exchange rates for one currency.',
    'flag.unbalanced':
        'The payments, change or refund payouts do not add up to the total.',
    'flag.currency_not_enabled':
        'The sale used a currency the business has turned off.',
    'flag.unknown_cashier':
        'The cashier is no longer a member of the business.',
    'flag.duplicate_receipt_number':
        'Another sale already has this receipt number.',
    'flag.licence_suspended':
        "The sale was made while the business's plan was suspended.",
    'flag.approval_missing':
        'A discount, price change, price level, refund or void had no manager approval.',
    'flag.reference_missing':
        'An electronic payment has no transaction reference.',
    'flag.original_missing':
        'A refund or void reached the server before this sale did.',
    'flag.original_arrived':
        'This sale has now reached the server and its refund or void was checked again.',
    'flag.not_the_sale_terms':
        "A refund used a different currency or exchange rate from the sale's.",
    'flag.over_refunded':
        'More was refunded than was sold, counting refunds from every till.',
    'flag.wallet_not_enabled':
        'A refund was paid to a customer wallet, which is not turned on yet.',
    'flag.already_voided': 'This sale was voided twice.',
    'flag.refund_of_voided_sale':
        'A refund was made against a sale that was already voided.',
    'flag.void_after_refund':
        'This sale was voided after part of it was refunded.',
    'flag.void_outside_window':
        'This sale was voided on another till or on another day.',
    'flag.other': 'The server noted a problem ({reason}).',
    'flag.exchange_unmatched':
        'The other half of this exchange has not reached the server yet.',
    'flag.exchange_matched':
        'The other half of this exchange arrived and was checked.',
    'flag.exchange_mismatch':
        'The refund and the new sale of this exchange do not agree on the credit.',
    'flag.exchange_reused':
        'Another sale had already used this exchange credit.',
    'flag.void_of_exchange':
        'A sale paid with an exchange credit was voided. Refund it instead.',
    'flag.stock_below_zero':
        'This sale took an item below zero while the shop blocks that. Another till may have sold it first.',
    'flag.ticket_closed':
        'This sale paid an open ticket that another till had already paid or deleted. Check the customer was not charged twice.',
    'flag.customer_missing':
        'This sale names a customer the server does not have. The sale is kept; check the customer in the back office.',
    'flag.wallet_without_customer':
        'Store credit was used or given without a customer. Nothing was posted to a wallet; check it in the back office.',
    'flag.wallet_overdrawn':
        "Store credit took the customer's balance below zero, probably on two tills offline. Check the balance in the back office.",
    'flag.wallet_customer_erased':
        'Store credit was posted to a customer whose details were erased.',
    'flag.wallet_not_returned':
        'Part of this sale was paid with store credit, but the refund did not put it back on the wallet.',
    'flag.account_without_customer':
        'Put on account without a customer. Attach the customer in the back office.',
    'flag.account_not_enabled':
        'Put on account for a customer whose credit is turned off.',
    'flag.account_customer_erased':
        'Put on account for a customer whose details were erased.',
    'flag.account_not_allowed':
        'Put on account by someone whose role does not allow selling on account.',
    'flag.account_over_limit': "Put on account over the customer's limit",
    'flag.account_currency_mismatch':
        "Put on account in another currency; converted at the sale's stored rate.",
    'flag.account_not_returned':
        'Part of this sale was put on account, but the refund did not take it off the account.',

    'stockFlag.archived_item':
        'The item was archived before this arrived. The stock still moved.',
    'stockFlag.unknown_item':
        'The item is not in the products any more. No stock moved.',
    'stockFlag.not_tracked': 'The item does not keep stock. No stock moved.',
    'stockFlag.invalid_quantity':
        'The quantity was zero, or part of an item sold each.',
    'stockFlag.reason_mismatch': 'The reason does not match the direction.',
    'stockFlag.note_missing': '"Other" was chosen without a note.',
    'stockFlag.shop_archived': "This till's shop is archived.",
    'stockFlag.unknown_person': 'The person is not one of the staff.',
    'stockFlag.approval_missing':
        "Made without stock rights or a manager's approval.",
    'stockFlag.unknown_adjustment':
        'Part of the adjustment arrived without the rest.',

    'stock.hidden': 'Hidden during a blind count',
    'stock.search': 'Search or scan an item',
    'stock.filter.all': 'All',
    'stock.filter.low': 'Low',
    'stock.filter.out': 'Out',
    'stock.filter.below': 'Below zero',
    'stock.asOf': 'As of last sync, {when}',
    'stock.notSynced':
        'Not synced yet. Connect to the internet once to see stock.',
    'stock.waitingOne': 'Includes 1 change from this till still to upload.',
    'stock.waiting': 'Includes {count} changes from this till still to upload.',
    'stock.status.below': 'Below zero',
    'stock.status.out': 'Out',
    'stock.status.low': 'Low',
    'stock.status.ok': 'In stock',
    'stock.level': '{quantity} {unit}',
    'stock.none': 'No items keep stock yet.',
    'stock.noneFound':
        'Nothing matches. Only items that keep stock are listed.',
    'stock.choose': 'Choose an item to see its stock.',
    'stock.noInventory': 'Stock is not part of this plan.',
    'stock.item.inShop': 'In this shop',
    'stock.item.lowAt': 'Low at {quantity}',
    'stock.item.recent': 'Recent changes here',
    'stock.item.noRecent': 'No adjustments in this shop yet.',
    'stock.item.waiting': 'Waiting to upload',
    'stock.item.add': 'Add stock',
    'stock.item.remove': 'Remove stock',
    'stock.reason.opening': 'Opening stock',
    'stock.reason.damaged': 'Damaged',
    'stock.reason.expired': 'Expired',
    'stock.reason.theft': 'Theft',
    'stock.reason.own_use': 'Own use',
    'stock.reason.correction': 'Correction',
    'stock.reason.other': 'Other',
    'stock.adjust.titleAdd': 'Add {name}',
    'stock.adjust.titleRemove': 'Remove {name}',
    'stock.adjust.why': 'Why?',
    'stock.adjust.howMany': 'How many ({unit})?',
    'stock.adjust.note': 'Note',
    'stock.adjust.noteOptional': 'Note (optional)',
    'stock.adjust.after': 'Now {now}, after {after}',
    'stock.adjust.save': 'Save',
    'stock.adjust.chooseReason': 'Choose why.',
    'stock.adjust.quantity': 'Enter a quantity above zero.',
    'stock.adjust.whole': 'Enter a whole number: this item is sold each.',
    'stock.adjust.noteNeeded': 'Say what happened in the note.',
    'stock.adjust.approval': 'Changing stock needs a manager.',

    'charge.short.title': 'Not enough stock',
    'charge.short.asOf': 'Going by the stock this till last synced.',
    'charge.short.line': '{name}: needs {needed}, {inStock} in stock',
    'charge.short.lineHidden': '{name}: needs {needed}',
    'charge.short.sellAnyway': 'Sell anyway',
    'charge.short.goBack': 'Go back',
    'charge.short.blocked':
        'This shop does not sell below zero. Remove the items, or ask a manager to add the stock on the Stock tab.',

    // Stage 5 slice 4b, ADR 0029 part 4b: counting stock on the till.
    'count.none': 'No count is open in this shop.',
    'count.choose': 'Counts in this shop',
    'count.kind.full': 'Full count',
    'count.kind.partial': 'Partial count',
    'count.kind.cycle': 'Cycle count',
    'count.blind': 'Blind',
    'count.status.counting': 'Counting',
    'count.status.review': 'In review',
    'count.review':
        'Counting has finished. A manager is reviewing this count, so it takes no more counts here.',
    'count.progress': '{counted} of {total} items counted',
    'count.search': 'Search or scan an item',
    'count.scan': 'Scan with the camera',
    'count.filter.all': 'All',
    'count.filter.todo': 'Not counted',
    'count.filter.done': 'Counted',
    'count.mine': 'Your count {quantity}',
    'count.mineNone': 'Not counted by you',
    'count.total': 'Everyone {quantity}',
    'count.notCounted': 'Not counted yet',
    'count.added': 'Added while counting',
    'count.recount': 'Recount',
    'count.waitingOne': '1 count from this till still to upload.',
    'count.waiting': '{count} counts from this till still to upload.',
    'count.noneFound': 'No item in this count matches.',
    'count.back': 'All counts',
    'count.sheet.add': 'Add',
    'count.sheet.set': 'Set my count to',
    'count.sheet.howMany': 'How many ({unit})?',
    'count.sheet.after': 'Your count now {mine}, after {after}',
    'count.sheet.save': 'Save',
    'count.problem.quantity': 'Enter a quantity.',
    'count.problem.whole': 'Enter a whole number: this item is sold each.',
    'count.scanned': '{name}: your count {quantity}',
    'count.scan.unknown':
        'No item has the code {code}. It may arrive when the till is online.',
    'count.scan.notStocked': 'The item with code {code} does not keep stock.',
    'count.scan.choose':
        'More than one item has the code {code}. Tap the right one.',
    'count.scan.closed': 'This count is in review and takes no more counts.',
    'countFlag.late':
        'The count was posted before this arrived. It was not counted.',
    'countFlag.cancelled': 'The count was cancelled. It was not counted.',
    'countFlag.not_started': 'The count had not started. It was not counted.',
    'countFlag.old_round':
        'The item was being recounted, so this earlier count was not counted.',
    'countFlag.unknown_round':
        'The item was not at that round. It was not counted.',
    'countFlag.other_shop':
        'The count is for another shop. It was not counted.',
    'countFlag.unknown_item':
        'The item is archived or unknown. It was not counted.',
    'countFlag.not_tracked':
        'The item does not keep stock. It was not counted.',
    'countFlag.other_count':
        'Another open count in this shop has the item. It was not counted here.',
    'countFlag.invalid_quantity':
        'A fraction of an item sold each. It was not counted.',
    'countFlag.below_zero':
        'It would have taken the count below zero. It was not counted.',
    'countFlag.unknown_count':
        'The server does not have this count. Nothing was saved.',

    'ticketFlag.ticket_closed':
        'Another till had already paid, deleted or merged it. This change was kept but not used.',
    'ticketFlag.ticket_two_tills':
        'It was changed on two tills at once. Check its lines.',
    'ticketFlag.ticket_approval_missing':
        "It was deleted without a manager's approval.",
    'ticketFlag.unknown_ticket':
        'The server does not have this ticket. Nothing was saved.',
    'ticketFlag.ticket_merge_stale':
        'It was merged from an out-of-date copy. Lines another till added since may be missing from the ticket it went into.',

    'tickets.title': 'Open tickets',
    'tickets.button': 'Open tickets',
    'tickets.buttonCount': 'Open tickets ({count})',
    'tickets.number': 'Ticket {number}',
    'tickets.save': 'Save ticket',
    'tickets.saveTitle': 'Save as a ticket',
    'tickets.saveAgain': 'Save {ticket}',
    'tickets.name': 'Name or table (optional)',
    'tickets.nameHint':
        'Leave it empty to use the number. No money is taken until it is paid.',
    'tickets.saved': 'Saved {ticket}. The cart is clear for the next customer.',
    'tickets.inCart': 'From {ticket}',
    'tickets.opened': 'Opened {ticket}.',
    'tickets.status.open': 'Open',
    'tickets.status.paid': 'Paid',
    'tickets.status.deleted': 'Deleted',
    'tickets.status.merged': 'Merged',
    'tickets.days.today': 'Today',
    'tickets.days.week': 'Last 7 days',
    'tickets.days.all': 'All',
    'tickets.everyone': 'Everyone',
    'tickets.empty': 'No tickets here.',
    'tickets.lineOne': '1 line',
    'tickets.lines': '{count} lines',
    'tickets.savedBy': 'Saved {when} by {name}',
    'tickets.savedWhen': 'Saved {when}',
    'tickets.closedWhen': '{status} {when}',
    'tickets.old': 'Old',
    'tickets.short': 'Short',
    'tickets.openOn': 'Open on {till} since {when}',
    'tickets.twoTills': 'Changed on two tills',
    'tickets.openTicket': 'Open {ticket}',
    'tickets.delete': 'Delete {ticket}',
    'tickets.deleteExplain':
        'No money was taken, so nothing is paid back. The ticket stays in the records.',
    'tickets.deleteReason': 'Reason',
    'tickets.deleteReasonNeeded': 'Say why it is being deleted.',
    'tickets.deleteConfirm': 'Delete ticket',
    'tickets.deleteApproval': 'Deleting {ticket} ({total}) needs a manager.',
    'tickets.replaceTitle': 'The cart has items',
    'tickets.replaceExplain':
        'Save them as a ticket before opening {ticket}, or clear them.',
    'tickets.replaceSave': 'Save them as a ticket',
    'tickets.replaceClear': 'Clear the cart',
    'tickets.openOnTitle': 'Open on {till}',
    'tickets.openOnExplain':
        '{till} opened {ticket} {when}. If both tills change it, someone will have to check the lines.',
    'tickets.openAnyway': 'Open it here',
    'tickets.currency':
        'This ticket is in {currency} and has items only {currency} can price. Open it on a till that sells in {currency}.',
    'tickets.broken': 'This ticket cannot be opened on this till.',
    'tickets.priceChanged': 'Prices changed since it was saved: {changes}.',
    'tickets.priceChange': '{name} {from} → {to}',
    'tickets.twoTillsNotice':
        'This ticket was changed on two tills at once. Check the lines.',
    'tickets.useOther': 'Use the version from {till}',

    // TKT-02, ADR 0030 part 6b: merging and splitting.
    'tickets.anotherTicket': 'another ticket',
    'tickets.inCartWith': 'From {ticket}, with {others}',
    'tickets.mergedInto': 'Merged into {ticket}',
    'tickets.splitFrom': 'Split from {ticket}',
    'tickets.warn.changedAfterMerge': 'Changed on {till} after the merge',
    'tickets.warn.mergedIntoClosed':
        'Merged into {ticket}, which was already closed',
    'tickets.warn.sourceClosed':
        '{ticket} was already closed elsewhere: its lines may be charged twice',
    'tickets.warn.splitFromClosed':
        '{ticket} was already closed: these lines may already be paid',
    'tickets.copy': 'Copy to a new ticket',
    'tickets.copyLabel': 'Copy {ticket} to a new ticket',
    'tickets.copied': 'Copied its lines to {ticket}.',
    'tickets.add': 'Add {ticket} to the cart',
    'tickets.replaceAdd': 'Add it to this cart',
    'tickets.added':
        'Added {ticket}. Save the ticket or charge to finish the merge.',
    'tickets.addLevel':
        '{ticket} is at another price level. Change one of them to match first.',
    'tickets.addDiscount':
        '{ticket} has a different cart discount. Take the cart discounts off first.',
    'tickets.addCustomer':
        '{ticket} is for another customer. Take the customer off one of them first.',
    'tickets.split': 'Split',
    'tickets.splitTitle': 'Split into a new ticket',
    'tickets.splitExplain':
        'Choose what moves to the new ticket. The rest stays in the cart.',
    'tickets.splitLess': 'Move one less {name}',
    'tickets.splitMore': 'Move one more {name}',
    'tickets.splitWhole': 'Move all of {name}',
    'tickets.splitWholeOnly': 'Moves whole',
    'tickets.splitMoving': 'Moving {moved} of {quantity}',
    'tickets.splitName': 'Name for the new ticket (optional)',
    'tickets.splitTotals': 'New ticket {moved} · Left in the cart {keep}',
    'tickets.splitDiscountStays':
        'The cart discount is an amount, so it stays with the items left in the cart.',
    'tickets.splitNothing': 'Choose at least one item to move.',
    'tickets.splitEverything': 'Leave at least one item in the cart.',
    'tickets.splitDone': 'Saved {ticket} with the items that moved.',

    'more.title': 'More',
    'more.sync': 'Sync',
    'more.lock': 'Lock',
    'more.switchCashier': 'Switch cashier',
    'more.appearance': 'Appearance',
    'more.appearance.system': 'System',
    'more.appearance.light': 'Light',
    'more.appearance.dark': 'Dark',
    'more.about': 'About',
    'more.version': 'Version {version}',
    'more.device': 'Till {code} · {name}',
    'more.metrics': 'Spike measurements',
    'more.metric':
        '{kind}: average {average} ms · worst {worst} ms · {count} times',

    'when.today': 'Today, {time}',
    'when.yesterday': 'Yesterday, {time}',
    'when.other': '{weekday} {day} {month}, {time}',
    'when.never': 'never',
    'day.today': 'Today',
    'day.yesterday': 'Yesterday',
    'day.other': '{weekday} {day} {month}',
    'weekday.0': 'Sun',
    'weekday.1': 'Mon',
    'weekday.2': 'Tue',
    'weekday.3': 'Wed',
    'weekday.4': 'Thu',
    'weekday.5': 'Fri',
    'weekday.6': 'Sat',
    'month.0': 'Jan',
    'month.1': 'Feb',
    'month.2': 'Mar',
    'month.3': 'Apr',
    'month.4': 'May',
    'month.5': 'Jun',
    'month.6': 'Jul',
    'month.7': 'Aug',
    'month.8': 'Sep',
    'month.9': 'Oct',
    'month.10': 'Nov',
    'month.11': 'Dec',

    // Stage 6 slice 1 (ADR 0031, CUS-01 to CUS-04): customers on the till.
    'customers.add': 'Customer',
    'customers.title': 'Customer',
    'customers.search': 'Name or mobile number',
    'customers.wallet': 'Store credit: {amount} · as of {when}',
    'customers.walletNone': 'No store credit',
    'customers.account': '{line} · limit {limit} · as of {when}',
    'customers.accountOff': 'Credit turned off: no new sales on account.',
    'customers.searchHint':
        'Type part of a name, or at least 3 digits of the number.',
    'customers.none': 'No customer found.',
    'customers.new': 'Add a customer',
    'customers.name': 'Name',
    'customers.phone': 'Mobile number',
    'customers.tin': 'TIN (optional)',
    'customers.vatNumber': 'VAT number (optional)',
    'customers.details': 'Keep their details',
    'customers.detailsWords':
        'Read out: "May we keep your name and number so we can find your purchases next time?"',
    'customers.messages': 'Send them messages',
    'customers.messagesWords':
        'Read out: "May we send you receipts and news by WhatsApp or SMS? You can say stop at any time."',
    'customers.save': 'Add and attach',
    'customers.remove': 'Remove customer',
    'customers.change': 'Change customer',
    'customers.chip': '{name} · {level}',
    'customers.spent': 'Spent {amount}',
    'customers.sales': 'Sales on this till: {count}',
    'customers.recent': 'Recent purchases',
    'customers.noSales': 'No purchases on this till yet.',
    'customers.use': 'Use {name}',
    'customers.levelKept':
        'The prices stay at {level}. Change the level if they should not.',
    'customers.errors.name': 'Enter a name.',
    'customers.errors.phone':
        'Enter a mobile number, such as 0771 234 567. A landline goes in the notes in the back office.',
    'customers.errors.tin': 'Enter the TIN as 10 digits.',
    'customers.errors.vat_number': 'Enter the VAT number as 9 digits.',
    'customers.errors.vat_needs_tin': 'A VAT number needs a TIN.',
    'customers.errors.details':
        'The customer must agree to us keeping their details. Without that, sell without a customer.',
    'customers.errors.phone_taken': 'This number belongs to {name}.',
    'customers.errors.phone_archived':
        'This number belongs to {name}, who is archived. Restore them in the back office.',
} as const;
