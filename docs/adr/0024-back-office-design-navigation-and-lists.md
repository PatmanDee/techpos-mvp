# 0024. Back-office design: the Sneat look, navigation and lists

- Status: Accepted
- Date: 2026-12-08
- Refines: [ADR 0014](0014-back-office-settings.md) (the shell and its navigation), [ADR 0015](0015-operator-console.md),
  [ADR 0007](0007-api-versioning-and-old-apps.md) (problem documents stay for the API)
- Spec: section 5 (back office), no requirement ID; this is presentation and navigation
- Tracking: [docs/SNEAT_UI_CHECKLIST.md](../SNEAT_UI_CHECKLIST.md) lists every item from the Sneat review and its state
- Code: `apps/platform/resources/css/app.css`, `resources/js/components/ui/*`, `resources/js/components/{app-sidebar,
  app-sidebar-header,nav-group,nav-main,nav-active-marker,data-table,user-avatar}.tsx`,
  `resources/js/hooks/{use-business-navigation,use-nav-match}.ts`, `resources/js/layouts/business/settings-layout.tsx`,
  `resources/js/pages/error.tsx`, `resources/js/components/{empty-state,hint}.tsx`,
  `resources/js/components/ui/date-time-picker.tsx`, `app/Support/Http/{Pagination,ErrorPage}.php`, `resources/images/sneat/`

## Context

The back office still looked like the Laravel starter kit. The product owner chose the Sneat admin template
(ThemeSelection) as the target: clean, minimal, a white card on a soft grey page for each piece of content. The free
Sneat edition is MIT; the demo the owner reviewed (`app.dess-deryl.in`) is Sneat **Pro**, a paid licence. The sidebar
had also grown to one long Settings group of nine pages.

## Decision

### Look

1. **The Sneat look, rebuilt on our stack.** Colours, radius, shadows and Public Sans are tokens in `app.css` (light and
   dark); the shadcn components keep their API. No Vue, Vuetify or Bootstrap is added.
2. **Only MIT material is copied.** Images from the free edition live in `resources/images/sneat/` with its `LICENSE`
   and a README listing each file. The Pro demo is a visual reference only: no Pro code, images or icons.
3. **No stock photos of people.** People without a photo get their initials on one of five tints, chosen from their id
   (`lib/tint.ts`); product, client and category rows use the same tiles.
4. **Forms are vertical with field icons** (`Input` takes `icon`; password fields show a padlock). **Modals** have a
   centred title, generous padding and the close button on the corner.

### Navigation

5. **The sidebar:**

   ```
   Dashboard
   — MANAGE
   Products ▸        All products · Add a product · Import from CSV · Categories · Price levels
   Stock ▸           Stock levels · Adjust stock · Adjustments · Stock counts · Receive stock ·
                     Goods received · Suppliers (Inventory module; ADR 0027, ADR 0028, ADR 0029)
   Staff ▸           Employees · Roles
   Shops and tills ▸ Shops · Devices
   Activity          who did what, and when (owners, and roles with "View activity")
   Settings          one page with tabs
   — CONSOLE         (operators) Clients · Plans · Tax rates · IMTT rates · Shared catalogue
   ```

   Groups fold; the one holding the current page opens by itself. Only pages the person may open, in modules the plan
   includes, are listed (ADR 0014, ADR 0016); the server still checks every request.
6. **Settings is one page** with a tab per area: Business, Currencies, Exchange rates, Payment methods, Plan. Each tab
   keeps its own URL and permission; a tab the person may not open is not shown, and the sidebar's Settings link goes to
   the first tab they may open. The pages are listed in `SETTINGS_PAGES`.
7. **Collapsed, the sidebar is an icon rail** with the logo mark. Hovering it, or moving keyboard focus into it, opens
   the full menu **over** the page without moving the content. The current top-level item has an indigo marker on the
   sidebar's edge.
8. **One matching rule:** a link matches its page and the pages below it; when several links in a list match, the
   longest wins (so "Add a product" beats "All products").
9. **Account settings** (profile, password, appearance) stay in the user menu, not the sidebar.

### Lists and errors

10. **Every list is one card**: optional filters and toolbar, the table (`components/data-table.tsx`), and a footer with
    "Showing x to y of z" and numbered pages.
11. **Lists that grow come in pages** with one shape, `App\Support\Http\Pagination::props()`:
    `page, last_page, per_page, total, from, to`. Clients, employees, devices and categories show 25; products and the
    shared catalogue 50; import history 10. A page past the end shows the last page, so archiving the last row on a page
    never leaves an empty list.
12. **Lists sort, resize and summarise on the server.** `App\Support\Http\Sorting` takes `sort` and `direction`
    for the columns a list names (anything else is the default); `Pagination::perPage()` takes `per_page` from
    `Pagination::SIZES` (10, 25, 50, 100) on every growing list. Figures above a list count the whole business, not the filtered rows, in
    one query; a costly figure (products below cost) is an Inertia deferred prop. Row actions, Edit included, go in
    one "⋮" menu (`RowActions`, `RowMenu`); dialogs open from it (`useDialogState`). Only a next step the row is
    missing (a till PIN) stays in view as a button.
    Sidebar count badges come from `navCounts`, one count query each, null where the person may not open the page.
    "Not synced for a day" is one rule, `Device::notSynced()`, for the badge, the bell and the devices figures.
13. **Products download as a CSV** with the import template's columns (ADR 0022) and the list's filters and order, so
    the file can be edited and imported again. Text a spreadsheet would run as a formula gets a leading quote.
14. **One content width.** Lists, tables and the two-column product form fill the 1440px column; settings forms and
    detail pages stay narrower. Edit actions use the pen-to-square icon.
15. **Navbar search and bell load on demand.** Ctrl+/ (⌘/) opens a search over the pages the person may open (from
    the navigation, in the browser) and products by name, SKU or barcode (`business.search`, JSON, up to 8). The bell
    (`business.notifications`, JSON) lists what needs attention now: the licence ending, in grace or suspended; tills
    not synced for a day; imports checked but not imported. Notices are worked out when asked, not stored, so there is
    nothing to mark read; each shows only to people who may act on it. Neither adds work to ordinary page loads.
16. **Activity is the audit log for people** (LPV-03). One sentence per entry ("Added the category Bakery"), who
    did it, the till if any, and when; newest first, 25 to a page; filter by person, area and dates (days in Harare).
    Sentences use only safe fields (names, codes, counts, currencies, rates), never ids, PIN data or cost amounts;
    an action without a sentence shows its name only. `activity.view` comes with the Owner role and can be given in a
    custom role; the Manager role does not have it. Entries are read only, as the audit log requires (ADR 0004).
17. **Browser errors use our own page** (`ErrorPage`, Inertia component `error`) for 403, 404, 500 and 503, with its
    strings sent as props because a missing page never reaches the web middleware. A 500 keeps Laravel's screen while
    debugging. An expired form (419) goes back with a message. API and JSON requests keep RFC 9457 problem documents.

### Words and first run

18. **Written for owners who are not technical.** Short sentences and everyday words. A word people may not know (SKU,
    VAT category, variant, price level, counter, till PIN, role, sync, exchange rate, CSV, IMTT) is explained in one
    visible line where it first appears on a page or in a dialog (`Hint`, or `Heading`'s `hint`), never only in a
    hover tooltip, which a phone cannot show. "Surcharge" is shown as "extra charge".
19. **Every empty state says what the thing is and gives the next step** as a button (`EmptyState`), or the steps to
    take when the next step happens outside the back office (signing in a till). A filtered list with no rows offers
    to show everything. In a table the empty state sits in `EmptyRow`, pinned to the visible width.
20. **The dashboard checklist leads a new owner in order:** shop, staff, PINs, products, then address, exchange rates,
    payment methods, the first till and two-step sign-in. Each step's button names its action; the next step is
    highlighted. Staff is done once anyone besides the first person is active and is optional, so a one-person shop is
    never held back by it; products is left out when the plan has neither selling nor stock.
21. **Times that start later use our date-and-time picker** (calendar, then hour and minute every 5 minutes), in the
    same `YYYY-MM-DDTHH:mm` Harare form the browser's field sent, so the server did not change.
22. **Every page works at 375px.** Only tables scroll sideways, inside their card; headers, toolbars and dialogs wrap.
    Grid columns that hold tables or wide forms carry `min-w-0`.
23. **Not decided yet:** footer Help and Support links wait for a help URL, WhatsApp number or support email. The
    ThemeSelection credit is not shown (owner's choice; MIT does not require it). The Manager role still does not get
    "View activity" by default (decision 16 stands).

## Consequences

- A new page or dialog explains its jargon with `Hint` and gives every empty list an `EmptyState` with a next step.
- A new back-office page uses `AppLayout` and cards; a new list uses the data-table parts and `Pagination`; a new
  setting area is added to the Settings tabs in `use-business-navigation.ts` and to `SETTINGS_PAGES`, not to the sidebar.
- A new top-level area (Sales, Reports) becomes one more sidebar group under MANAGE.
- Copying anything from Sneat Pro needs a Pro licence first; until then the checklist marks such items "own build".
- The design work still open (search, notifications, summary figures, table extras, two-column forms) is tracked in
  [docs/SNEAT_UI_CHECKLIST.md](../SNEAT_UI_CHECKLIST.md).
