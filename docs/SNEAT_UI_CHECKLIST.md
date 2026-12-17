# Sneat UI checklist

Every item from the review of the Sneat Pro demo (`app.dess-deryl.in`, reviewed 2026-12-08) and the free Sneat
template, with what ZimOrbit does about it. Decisions are in [ADR 0024](adr/0024-back-office-design-navigation-and-lists.md).

Tick an item when it is merged and checked in the browser, in light and dark. Keep "Skip" items here with the reason,
so nobody re-opens them by accident.

- **Do**: build it. **Later**: build it when the data exists (usually sales, Stage 4+). **Skip**: not for us, with why.
- Sneat Pro is a paid licence: we copy the look, never its code or images (ADR 0024, decision 2).

## 1. Look and feel

- [x] Sneat colours, radius, shadows and Public Sans, light and dark (`app.css`)
- [x] White cards on a soft grey page; buttons, inputs, selects, badges, menus restyled
- [x] Sign-in pages: one card with the logo and quiet background shapes
- [x] ZimOrbit logo (wordmark expanded, planet mark collapsed), favicons, web manifest
- [x] Avatars: tinted initials (no stock photos of people)
- [x] Modals: centred title, padding, corner close button
- [x] Error pages 403, 404, 500, 503 with the Sneat illustration; 419 goes back with a message
- [x] Edit actions use the pen-to-square icon (`SquarePen`) everywhere, not the plain pen
- [ ] Do: small uppercase field labels on forms, as the demo uses (decide once on a real form; may hurt readability)
- [ ] Skip: theme customizer (the gear on the right edge). Owners do not need layout options; appearance is in account
  settings and the navbar switch.

## 2. Sidebar and navigation

- [x] Folding groups; the group holding the current page opens by itself
- [x] Regrouped: Dashboard · MANAGE: Products ▸, Staff ▸, Shops and tills ▸, Settings · CONSOLE for operators
- [x] Settings is one page with tabs (Business, Currencies, Exchange rates, Payment methods, Plan)
- [x] Direct links for frequent actions: Add a product, Import from CSV
- [x] Collapsed icon rail with the logo mark; hover or keyboard focus opens it over the page
- [x] Indigo marker on the sidebar edge for the current section
- [x] One lit link per list: the longest match wins (the console's /admin no longer lights up on every console page)
- [x] Larger wordmark in the sidebar header
- [x] Section headings with a short leading line
- [x] Count badges on items, from real data: employees without a PIN, tills not synced for a day (or never, a day after
  registering), catalogue barcodes waiting for review (operators). One count query each, shared as `navCounts`; null
  (no badge) where the person may not open the page. A folded group shows its items' total; the icon rail shows a
  dot. Checked: counts reach the page (all zero for the signed-in business, so no badge showed); Pest covers the
  numbers.
- [x] Checked in the browser (2026-12-08): folding groups, Settings tabs, rail and peek, light and dark
- [x] Rail and peek with the business switcher open (2026-12-09). It did break: the menu renders outside the panel,
  so opening it closed the peek and left a squashed half-width sidebar under the menu. Now a menu opened from the
  peek (any `aria-haspopup` button) keeps it open; when the menu closes the peek folds back unless the pointer is over
  it or the menu was closed from the keyboard. Focus the menu hands back after a click no longer reopens it. Checked
  with the mouse (open, click away) and the keyboard (Tab, Enter, Escape).
- [ ] Skip: third menu level. Our groups are short enough with two levels.

## 3. Navbar and page frame

- [x] Floating navbar card with menu toggle, theme switch and the user menu with an online dot
- [x] Navbar, page and footer share one centred 1440px column (measured: navbar, title and first card start at the same
  pixel)
- [x] Page title is the breadcrumb line ("Products / **New product**", parents as links); breadcrumbs are out of the
  navbar. The Settings page heading opts out (its tabs show the place).
- [x] One content width: lists, tables and the two-column product form fill the 1440px column (business pages and the
  console's clients and shared-catalogue lists); settings forms and console detail pages stay narrower. Taken when the
  896px cap squeezed the products list (names and SKUs wrapping, the row menu cut off).
- [x] Search in the navbar with Ctrl+/ (⌘/ on a Mac): pages the person may open, and products by name, SKU or barcode
  (up to 8, active first). Arrow keys and Enter. Checked light and dark.
- [x] Notifications bell: licence ending within 7 days, in grace or suspended; active tills not synced for a day;
  imports checked but not imported. Worked out when the bell opens, nothing stored or marked read; each notice only to
  people who may act on it. "Imports finished" became "imports waiting": imports finish inside the request. Checked:
  empty state, light and dark.
- [x] Footer with © year and the app name, in the content column
- [ ] Later: Help and Support links in the footer. The owner has no help URL, WhatsApp number or support email yet
  (asked 2026-12-08); add them when there are.
- [ ] Skip: the ThemeSelection credit in the footer. The owner chose not to show it (2026-12-08); MIT does not require
  it, and their LICENSE stays in `resources/images/sneat/`.
- [ ] Later: language switcher, when the back office is translated into Shona or Ndebele
- [ ] Skip: shortcuts grid in the navbar; the sidebar's direct links and search cover it

## 4. Dashboard

- [x] Welcome card with the next setup step and the Sneat illustration (light and dark)
- [x] Statistic tiles: shops, people, devices, currencies, with "Manage" links
- [x] Setup checklist with progress bar; business summary card
- [x] First-run guidance: the checklist is numbered in the order a new owner sets up (shop, staff, PINs, products, then
  address, rates, payments, the first till and two-step sign-in). The next step is highlighted with its explanation and
  a filled button; each step's button says what it does ("Add a shop", "Set PINs"). Staff is optional (a one-person
  shop) and does not count towards "steps away from selling". Products is left out on a plan without selling or stock.
  Checked light and dark, desktop and 375px.
- [ ] Later: sales, revenue and payments charts and the "change %" on tiles (need sales and history, Stage 4+)
- [ ] Later: recent transactions list (needs synced sales)

## 5. Lists and tables

- [x] One card per list: filters, toolbar, table, footer
- [x] "Showing x to y of z" and numbered pages on every growing list; past the end shows the last page
- [x] Status badges, tinted tiles for rows, edit button per row; chosen rows tinted
- [x] Applied to products, clients, employees, devices, categories, import history, shared catalogue, catalogue
  suggestions
- [x] Shops and counters in the same style: figures (shops, counters, devices signed in, archived), a card per shop
  with its code, address, devices and counters, "⋮" menus, a dashed "Add a shop" card, archived shops in their own
  card
- [x] Price levels as cards (like Sneat's role cards): what the level is for, Default and Built-in badges, how many
  active products have a price on it with a bar, rename (pen-to-square) and archive in the "⋮" menu, and a dashed
  "Add a price level" card
- [x] Summary figures above lists, from real data (products: total, not for sale, below cost (loaded after the page,
  only for people who see costs), archived; employees: active, no PIN, deactivated; devices: active, not synced in 24h
  or never, deactivated)
- [x] Rows-per-page selector (10, 25, 50, 100) on products, employees and devices
- [x] Rows-per-page on categories, import history, the console's clients and the shared catalogue too (2026-12-09).
  Their servers read `per_page`; client filters and catalogue searches keep the chosen size. The shared catalogue now
  also shows the last page for a page past the end. Covered by Pest; not seen in the browser, as no list there had
  more than 10 rows (the menu shows from 11).
- [x] Sortable columns, server-side (products: name, category, SKU, status; employees: name, role, PIN; devices: name,
  shop, last sync). Inactive employees and devices stay last.
- [x] Export to CSV (products; the import template's columns, the list's filters and order; costs only for those who
  see them). A variant's second and later packs are on their own rows, which the import refuses as they are.
- [x] "⋮" menu per row: Edit (or Rename) and Archive together (`RowActions`) on products, categories, price levels,
  shops, counters, roles and plans; Reset PIN and Deactivate for employees; Deactivate for devices. "Set PIN" stays
  in view while someone has none, as the next step. The product name still links to its edit page.
- [x] Product photo thumbnails in the products table (first image; initials without one)
- [x] Checked the products table with real rows (2 products, thumbnails, row menu) at full width
- [ ] Later: exchange-rate history in pages (grows slowly)
- [x] Empty states say what the thing is and give the next step with a button (`components/empty-state.tsx`): products
  (add or import), categories, tills (how to sign one in), exchange rates (or "turn on another currency first"),
  employees ("only you so far"), and the console's clients, plans, rates and catalogue. In a table they sit in
  `EmptyRow`, pinned to the visible width so a phone shows them whole.
- [x] Plain words: jargon is explained in one visible line where it first appears (`components/hint.tsx`, `Heading`'s
  `hint`): SKU and margin, VAT category, variant, price level, counter, till PIN, role, sync, exchange rate, CSV,
  surcharge (now "extra charge") and IMTT; console: licence, grace, module, VAT and IMTT rates, catalogue suggestions.
  Hints are text, not tooltips, so they can be read on a phone.
- [x] Roles as cards like price levels: built in or your own, how many people, discount and refund limits ("None" for
  zero), what they may do as a ticked list, and a dashed "New role" card
- [x] Checked every back-office and console page at 375px (2026-12-08): nothing wider than the screen except tables,
  which scroll inside their card. Fixed: the product form's columns (grid items now shrink), dashboard steps (button on
  its own row on a phone), empty states inside wide tables.
- [ ] Skip: inline stock toggle in the table. Availability changes are audited and should be deliberate (edit page).
- [x] Stock pages (ADR 0027, 2026-12-11), laid out like the products list: stock levels (four figures, stock value at
  cost loaded after the page for people who see costs, shop, category and status filters, search, sort, "⋮" menu with
  History and Adjust), each item's stock by shop with its movements (shop, type, person and date filters), the
  adjustments list, one adjustment, and Adjust stock (find items, add, remove or set the count, review, then save).
  Status badges: below zero (red), out (grey), running low (amber). Stock group in the sidebar, with a badge for items
  below zero or running low. Covered by Pest.
- [x] Stock, slice 2b (ADR 0027 part 8, 2026-12-11): Business details has a "Selling below zero" card (allow, warn,
  block, with a hint for the chosen one); the adjustments list marks till adjustments with problems "Needs attention"
  (amber badge); one adjustment lists its flags in an amber alert; Adjust stock's shop and reason selects show "Choose a
  shop" and "Choose a reason". Covered by Pest; not yet seen in the browser.
- [x] Suppliers and goods received (ADR 0028, 2026-12-12): Suppliers list (active and archived tabs, search, sort,
  row menu with Edit, Receive stock, Archive or Restore) and form (Supplier, Contact, Paying them cards); Goods
  received list (shop and supplier filters, "Reverses" badge); one receipt (details, lines with cost before → after,
  "Reversed" badges, Reverse lines dialog with a checkbox per line); Receive stock (shop, supplier with an "Add a
  supplier" dialog, invoice, currency and rate, item search with packs, review, then save). Three new links in the
  Stock group. Covered by Pest; seen in the browser only empty (no items track stock in the dev business).
- [x] Stock counts (ADR 0029, 2026-12-13): Stock counts list (shop and status filters, status badges, "Blind" badge,
  counted of total), New count / Change (full, partial and cycle as option cards with a line each, category and
  supplier tick lists, item search, blind and recount options with hints), and one count: draft (Start, Change,
  Cancel), counting (scan or find, quantity, "Your count" with a pencil dialog, progress, Finish counting, live
  refresh), review (unsynced-tills alert, found / missing / shrinkage figures, expected, difference and value columns,
  "Over the limit" rows, recount tick boxes, Post, Count more, Cancel) and posted. A new Stock counts link in the Stock
  group. Covered by Pest; seen in the browser only empty (no items track stock in the dev business).
- [x] Till entries that did not count (ADR 0029 part 4b, 2026-12-13): on one count, an info alert lists the entries
  from tills stored with a flag, one line per reason in plain words ("2 arrived after the count was posted"). It
  refreshes with the counting page. Covered by Pest; not yet seen in the browser.
- [x] Supplier orders by WhatsApp (SUP-09, ADR 0028 part 10, 2026-12-14): an "Order from a supplier" button on Stock
  levels (keeps the shop filter); Order from a supplier (supplier and shop selects, the supplier's WhatsApp number or
  a link to add one, a note, ticked rows of what is low, out or below zero with status badges, low-at, the supplier's
  code and "Also from" lines, Order as (single or pack) and quantity, item search to add more, "Save and send on
  WhatsApp"); Supplier orders list (shop and supplier filters, Received column); one order (lines with pack, stock
  units and the level then, a "Send it on WhatsApp" card with the message, Open WhatsApp and Copy the text, the
  deliveries received, Receive this order). Receive stock started from an order shows an info alert with "Receive
  without the order" and locks the shop and supplier; a receipt links its order. A new Supplier orders link in the
  Stock group. Covered by Pest; not yet seen in the browser.
- [x] Customers (CUS-01 to CUS-05, ADR 0031, 2026-12-14): a Customers group in the sidebar after Stock (All
  customers, Add a customer, Groups). The list like the products list: search by name or phone, group and active or
  archived filters, sortable columns (name, phone, group or level, spend in the base currency, last purchase, a
  messages badge), "⋮" row menu. The form in cards with an icon in every field; when adding, the two consent
  checkboxes with the words to read out. One customer's page: details, spend (base and per currency), purchases in
  pages with refunded and voided badges, consent history, and Edit, Archive or Restore, Change consent, Download data
  and Erase (a danger dialog with the password and the name typed, owner only). Groups as a list with a name and level
  dialog, archive and restore. Covered by Pest; not yet seen in the browser.
- [x] Store credit and messages (WAL-01, WAL-04, WAL-05, NOT-05, ADR 0032, 2026-12-14): on a customer's page a
  Store credit card above Consent (balances per currency in large tabular figures, an Overdrawn badge and hint, the
  latest entries with a signed amount, **Adjust** opening a dialog with currency select, amount, an Add credit / Take
  credit away toggle and a required note, and **Send on WhatsApp** opening a dialog with Open WhatsApp). Customers ▸
  Store credit: an as-at date picker, Download CSV, a card per currency (owed, overdrawn in red, customers), and the
  customers with their balances in pages. Customers ▸ Messages: this month's count card and a table by month, kind
  and way. Covered by Pest; not yet seen in the browser.
- [x] Credit book (CRD-01 to CRD-04, CRD-06, CRD-07, ADR 0033, 2026-12-14): on a customer's page a Credit card (the
  balance in large tabular figures, limit, available and terms, an Over the limit badge, the latest entries with a
  signed amount, and dialogs for **Settings**, **Record a payment** (currency, amount, method, reference when the
  method needs one, date picker), **Adjust** with a required note and **Opening balance**, plus a **Statement** link).
  Customers ▸ Credit book: an as-at date picker, Download CSV, Import, a card per currency (owed, paid ahead, the age
  bands, overdue) and the customers in pages. The statement page: a period picker, Print (the browser saves it as
  PDF; a print rule hides everything but the statement), Send statement and Send reminder. Import opening balances:
  Download the template, choose a file, and errors listed by row. Covered by Pest. Credit book and import seen in the
  browser (2026-12-14, light and dark, 375px, no customers yet); the credit card and statement not yet.
- [x] Shifts (SHF-01, SHF-02, SHF-04 to SHF-10, ADR 0034, 2026-12-14): a Sales group in the sidebar (Receipt icon)
  with Shifts (CalendarClock icon), also in the navbar search. The list: shop (when there is more than one), till,
  person and status selects, from and to date pickers, an "Over the threshold" checkbox, Clear, Download CSV, a table
  with a status badge (Open or Closed, and "Open N days" in warning) and the difference per currency, an empty state with a
  hint, and pages. One shift, laid out to print (`data-print-page`): facts, flags in a warning box, a card per
  currency (float, cash in and out by kind, expected, counted, difference in red with an "Over the threshold" badge), the approval,
  other methods marked unverified, counts, cashiers and events, then Print, Send on WhatsApp (or a hint when there
  is nothing to send) and "Close this shift" (a dialog with a required reason). Settings ▸ Currencies: "Notes and
  coins counted" (comma-separated) and "Difference that needs approval" for each currency with a smallest cash. The
  bell warns about shifts open more than a day. Covered by Pest. The empty list and the Currencies fields seen in the
  browser (2026-12-14, light and dark, desktop and 375px); one shift not yet, as there are no shifts.
- [x] Expenses and Profit (EXP-01, EXP-03, SHF-03, ADR 0035, 2026-12-15): an Insights group in the sidebar (ChartColumn
  icon) with Profit (TrendingUp icon) and Expenses (Banknote icon), also in the navbar search. Expenses: till pay-outs
  not recorded yet with "Record as expense", shop and category selects, from and to date pickers, Clear, the total,
  and a table with a Reversed badge, the rate, the receipt link and Reverse (a dialog with a required reason). Add an
  expense: one card, with the duplicate warning above a button that then says "Save it anyway". Profit: period
  buttons and dates, tills that may have more to send in a warning box, the sum line by line, the percentage of
  sales covered, and the items with no known cost. Covered by Pest. Profit (with real sales, none with a cost price),
  the empty Expenses list and the form with its errors seen in the browser (2026-12-15, light and dark, desktop and
  375px).
- [ ] Check the customer pages in the browser, light and dark, desktop and 375px, with real rows.
- [ ] Check the store credit card, the Store credit and Messages pages in the browser, light and dark, desktop and
  375px, with real rows.
- [ ] Check the credit card, Credit book, statement (printed and saved as PDF) and import pages in the browser,
  light and dark, desktop and 375px, with real rows.
- [ ] Check the stock pages in the browser, light and dark, desktop and 375px, with real rows.
- [ ] Check the Shifts list, one shift (printed too), the office close and the Currencies cash-up fields in the
  browser, light and dark, desktop and 375px, with real shifts from a till.
- [ ] Check Expenses with rows, the receipt photo, the duplicate warning, "Record as expense" and Reverse, and Profit
  with costs, in the browser, light and dark, desktop and 375px.

## 6. Forms

- [x] Vertical forms with an icon in every field; icon turns primary on focus
- [x] Date fields use our own calendar (`components/ui/date-picker.tsx`, Sneat-style look, no new package): date in
  words, month arrows, today ringed, chosen day filled, min/max greyed, Today and Clear, full keyboard. Used on
  Activity, licences, VAT and IMTT rates. Checked light and dark.
- [x] Date-and-time picker (`components/ui/date-time-picker.tsx`) for exchange rates and payment method prices and
  fees: our calendar, then hour and minute menus (every 5 minutes), days before today greyed. A new day starts at
  08:00, or the next whole hour when it is today. The value keeps the `datetime-local` shape, so the server is
  unchanged. No browser date or time inputs remain. Checked light and dark, desktop and 375px.
- [x] Account settings: pill tabs and each section in a card
- [x] Business settings pages on cards
- [x] Product form in two columns: details, images, variants (with their prices) and price history on the left;
  Organisation (category, VAT, availability) and the till button on the right. Prices stay inside each variant, because
  every variant has its own; Sneat's separate Pricing card does not fit.
- [x] Page header with the title on the left and Cancel, Save on the right (Save no longer at the end); archive and
  restore in the header's "⋮" menu
- [x] "Add a category" link next to the category field: the name dialog opens in place, the server goes back to the
  form (`for_product`), and the new category is chosen. Checked: dialog opens, light and dark. Not yet clicked through
  with a real save in the browser (it would add a category to the signed-in business); covered by Pest.
- [x] Product form, each variant: "Track stock" with its hint, "Low stock at" in the variant's unit, and a "Stock
  and history" link for people who see stock. The unit select is disabled, with a line saying why, once the
  variant's stock has moved (ADR 0027). Covered by Pest; not yet seen in the browser.
- [ ] Payment checks (ADR 0036, flag `PaymentChecks`): the list with totals, cashiers, filters and both warnings; one
  payment with its history and same-reference payments; the three dialogs; the checkbox on a payment method; the split
  on a shift. Covered by Pest; not yet seen in the browser (light and dark, desktop and 375px).
- [ ] Skip: "Save draft / Publish". A product is either available for sale or not; drafts would confuse tills.
- [ ] Skip: rich-text description editor. Descriptions are short and print on nothing.
