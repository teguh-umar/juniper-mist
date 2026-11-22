# Licences menu page and dashboard cards (mist 0.3.0-rc2) - short design

Status: DRAFT, waiting for the user's approval. Nothing is built.
Follows `2026-11-22-license-visibility-design.md` (options 2 and 3 of that design; option 1, the tab on the
Connection page, is done).

## Intent
The user wants licence status without opening a Connection: a "Licences" entry in the mist sidebar menu and
dashboard cards that show, at a glance, whether licences are short and when the next one expires.

## Decisions by the user (2026-11-22)
- Approach A: one shared renderer, a menu page, a card provider class.
- No extra cron task: licence data keeps refreshing with the device sync (default every 7 days). The cards
  therefore show data up to a week old for "in use"; days-to-expiry is computed live from stored end dates.

## Goals
- Sidebar entry "Licences" under Juniper Mist, page `front/license.php`: the same tables as the Connection tab,
  one section per connection the user may read.
- Two dashboard cards (group "Juniper Mist"), each a clickable big number that opens the page:
  1. "Licence types with a problem": number of (connection, licence type) rows whose level is `danger`
     (short, or every subscription expired, or next expiry within 30 days).
  2. "Days to next licence expiry": the smallest `days_left` over active subscriptions of all readable
     connections.
- Colour: card 1 green at 0, red at 1 or more; card 2 green above 90 days, yellow 31-90, red 30 or less.
  Grey with a tooltip ("No licence data yet" / "No subscription with an end date") when there is nothing to judge,
  never a green that means "no data".

## Non-goals
Card 3 (used vs owned chart), dashboard filters on the cards, CSV export or GLPI Search integration, a faster
licence cron, notifications, any new right, any new Mist call or table.

## Anti-goals
A card or the page must never show another entity's connection; a user without the right must not learn numbers
(card shows 0, grey, no link); a card must never throw (a provider failure shows 0 grey, not "Error rendering
card"); no raw token, org id or site id in output.

## Constraints (from the project and GLPI 11, checked in core source)
- Card colour (REVISED after the final review): core merges the card's stored options, which always carry a background
  colour, OVER the provider result, so a provider's own `color` is always replaced. The provider returns the colour as
  `mist_color` and a small widget type `mistBigNumber` (hook `dashboard_types`, chained like the cards) paints it.
  Inactive connections do not count towards the cards; a provider failure is logged and shown as "Licence data unavailable".
- Card hook: `$PLUGIN_HOOKS['dashboard_cards']['mist'] = '<callable>'` (the function receives the cards of the plugins
  before it and must merge, never replace); core merges its array result
  (`Grid::getAllDashboardCards`, `Plugin::doHookFunction(Hooks::DASHBOARD_CARDS)`). Each card:
  `['widgettype' => ['bigNumber'], 'group' => ..., 'label' => ..., 'provider' => 'Class::method']`. The provider
  MUST be a `'Class::method'` string (a Closure renders "Error rendering card!") and receives one array; it returns
  `['number', 'url', 'label', 'icon', 'color', 'alt']` for `bigNumber`.
- Menu: add an `options['license']` entry in `src/Menu.php`; `lib/pgnsuite/Menu.php` stays untouched (CANON
  hashes). Entry keys must be unique in the suite sector. The sidebar is cached in the session: log out and in after
  installing.
- Page: list-style page = `Html::header(...)` + own output + `Html::footer()`, header call modelled on
  `front/device.php`. Entity scope through `DbConnectionStore::visible()` only (REVISED during planning: `Connection::can()` needs the
  `plugin_mist_config` right and would hide licences from monitoring-only users; the page shows the connection name
  and licence numbers, never host, org or token). Only a user with the config right sees a raw licence error text.
- Right: `plugin_mist_monitoring` READ (existing). GET-only page, no POST, no new CSRF surface.
- Suite rules: every version starts as rc; shared `lib/pgnsuite/*` byte-identical; commits local only, push only on
  the user's order; shipped strings through `__()` with domain `mist`.

## Approaches
A. Shared renderer + menu page + card provider class (chosen). B. Page with its own queries: duplicates logic and can
disagree with the tab. C. GLPI Search list: heavier, data is a summary not records; possible later for export.

## Design (calls marked [call] are mine)
- `src/LicensePanel.php`: `LicensePanel::render(int $connection_id, array $connection): void`, the body of today's
  `Connection::showLicenses()` moved as is; `Connection::showLicenses()` becomes a one-line call. No behaviour change
  on the Connection tab (existing static tests keep passing, moved to the new file where they inspect the method).
- `front/license.php`: right check, header, for each readable connection a heading with its name and
  `LicensePanel::render`; "No Mist connection to show." when there are none; an inactive connection is marked "(inactive)".
- Pure `LicenseReport::summarize(list<array> $reports): array{problem_types: int, next_days: ?int, has_data: bool}`
  where each report is a `LicenseReport::build()` result; unit tested. [call] `next_days` ignores rows with owned 0.
- `src/LicenseCards.php`: `cards(): array` (the hook callable body, also named by a thin `plugin_mist_dashboardCards()`
  in `setup.php`), `problemTypes(array $params = []): array`, `nextExpiry(array $params = []): array`. Providers gather the
  reports of the readable connections, call `summarize`, and wrap everything in try/catch (failure = number 0, grey).
  Tooltip (`alt`) carries the date of the OLDEST `license_synced_at` among the connections counted [call: data age goes
  in the tooltip, the label stays short].
- Card URL: the page URL through `Html::getPrefixedUrl('/plugins/mist/front/license.php')`. Icons: `ti ti-license` and
  `ti ti-calendar-time` [call].
- Version [call]: `0.3.0-rc2` (rc1 stays the staging build); CHANGELOG keeps one section, retitled `## 0.3.0-rc2`.
- Tests: `LicenseReport::summarize` unit cases (none, no data, mixed levels, two connections, owned 0 ignored, rows without
  end date); static tests that the menu has the `license` option, the page checks the right and has no form, the hook is
  registered, every card has a `'Class::method'` provider string that exists, providers wrap try/catch and check
  `Session::haveRight`; existing menu/wiring tests updated for the new entry.
- Staging 2 check (needs the user's approval in that session): copy the changed files, no schema change, no install;
  render the page and call both providers in a CLI script as the super-admin and as a user without the right; log out and
  in once for the menu; compare numbers with the Connection tab (2 problem types, next expiry 86 days on 2026-11-22).

## Left to the builder
Exact markup of the page headings, the card colour hex values (Tabler palette used by GLPI), strings.
