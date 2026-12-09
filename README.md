<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Setup — fresh clone

`vendor/` and `public/build/` are git-ignored and regenerated per machine.
Prerequisites: PHP ^8.3, Composer, Node/npm.

```bash
1. git clone https://github.com/Sanat-das/Manage-Hosting-CRM.git
2. cd Manage-Hosting-CRM      # the clone root is the Laravel app root
3. composer install
4. npm ci && npm run build
5. Copy-Item .env.example .env  # Windows
   # cp .env.example .env       # macOS / Linux
6. php artisan key:generate
7. php artisan migrate
8. php artisan serve
```

Alternatively `composer run setup` from the clone root installs dependencies, seeds
`.env`, generates the app key, migrates, builds the front-end and links storage.

SQLite gotcha: `.env.example` defaults to sqlite with
`DB_DATABASE=:memory:`, which cannot be shared across processes. For local
dev set `DB_DATABASE` to a file path (e.g. `database/database.sqlite`,
create the empty file first if needed) or configure MySQL.

Note: on a fresh DB `/` redirects to the `/install` wizard.

## Billing & Recurring

Orders are **one-time transactions** (WHMCS model); renewals are maintained by
each purchased **product/service** — an `order_items` row — independently.
Every order item carries its own `billing_cycle`, `next_invoice_date`,
`next_billing_date`, `last_billing_date`, `billing_cycles_count` and a snapshot
of the product's `recurring_cycles_limit`.

Two pointers drive each service:

- `next_invoice_date` is the **generation pointer** — the period the next
  invoice will be raised for. `billing:recurring`
  (`BillingService::processRecurringBilling`) bills the items due inside the
  `renewal_invoice_days` window and advances this pointer by the item's own
  cycle months from its own due date, so a period is never billed twice and an
  early-generation window never drifts the billing anniversary.
- `next_billing_date` is the **pay-by pointer** — the date the customer must
  pay by. Generation never moves it; only a settled invoice does
  (`advanceBillingSchedule`, on `InvoicePaid`), so an unpaid period never reads
  as collected.

Each invoice line records the period it billed (`billed_due_date`,
`billed_cycle_months`), which is what lets a voided or cancelled invoice hand
the period back on both pointers. The order's dates are a summary of its items
(the earliest of each pointer) and are re-derived, never written from a form.
The admin Billing tab edits one service's schedule; moving it backwards is
allowed but warns, because it can re-bill an already-invoiced period unless an
open invoice blocks it. Legacy orders created before the per-item columns fall
back to the order's cycle and date.

### Recurring cycles limit

`products.recurring_cycles_limit` (0 = unlimited) caps how many billing cycles
**each purchased service** may be invoiced for. The limit is snapshotted onto
the order item at order time, and the item's own counter (`billing_cycles_count`)
is authoritative: the **initial order invoice counts as cycle 1** — so a limit
of **12 means the initial invoice plus 11 renewals**. Once an item's counter
reaches the limit, that item stops renewing (its generation pointer is cleared,
and the pay-by date with it once nothing is owed) without affecting any sibling
item on the same order.

### Auto-termination / fixed term

Each purchased service has its own fixed term, taken from its product's
`auto_terminate_value` + `auto_terminate_unit` (days / months / years;
0 = disabled). The term is measured from the order's **earliest activation**
(the first `order_status_history` row that moved it to `active` — all services
on an order activate together). When a service's term end passes,
`BillingService::processAutoTerminations` ends **that service's** recurring
billing (its `next_billing_date` is cleared — the same end-state as the cycle
limit), independent of its siblings. The order is terminated through the
guarded state machine only when **nothing remains on a recurring schedule** —
so single-service orders behave as before, and an order keeps running while at
least one service is still active. Legacy orders without an activation audit
row are skipped. `billing:recurring` runs auto-termination before the renewal
pass.

### Quantity & Service Behaviour

`products.quantity_behaviour` is the single switch controlling how an ordered
quantity is interpreted:

- **none** — sold without a quantity selector; the order form locks the
  quantity to 1;
- **multiple_services** (default) — each quantity ordered is an independent
  service instance;
- **scaling** — the quantity scales a single service (e.g. CPU cores,
  storage).

The legacy `sell_single` flag was removed — `none` is its replacement, and
existing single-unit products were migrated to it automatically.

## Slack-like Chat

Staff channels, DMs, group DMs, threaded messages, reactions, mentions, file
attachments, typing and presence, read receipts, search, plus a customer inbox
that reuses the same engine. Full reference lives in
[docs/chat-slack.md](docs/chat-slack.md).

### Reverb setup

Realtime is Laravel Reverb, self hosted, no SaaS websocket required. Install
uses the additive config in `config/broadcasting.php` (`reverb`, `log`, `null`
only) and `routes/channels.php`, plus Echo plus `pusher-js` and
`resources/js/reverb-config.js`. The browser config is rendered at request time
as `window.__REVERB__` from `App\Support\ReverbConfig` so the committed
`public/build/` does not need a per install rebuild. `REVERB_APP_SECRET` is
never sent to the client. On a fresh clone `.env.example` ships
`BROADCAST_CONNECTION=log`; once `scripts/reverb-service.ps1 -Register` is done
on the IIS host, flip the installed `.env` to `BROADCAST_CONNECTION=reverb` and
run `php artisan config:clear`. See the operations section in
[docs/chat-slack.md](docs/chat-slack.md) for the Windows service and IIS
WebSocket reverse proxy.

### Channel types

`chat_conversations.type` is one of `channel`, `dm`, `group_dm`,
`customer_inbox`. Channels have a derived slug, optional `is_private` and
`department` string, plus `topic` or `purpose` and `archived_at` freeze.
`dm` and `group_dm` are staff only, `customer_inbox` is a single customer or
guest plus assigned operators via a `guest_token`. Archiving freezes writes
without deleting history, and archived rooms remain searchable with
`conversation_archived: true`.

### Entity links

Messages can attach references to `Product`, `Customer`, `CustomerContact`, or
`Ticket` via `message_entity_links` (polymorphic). Composer typeahead is
`GET /admin/chat/search-entities`, attach is
`POST /admin/chat/messages/{message}/entity-links`, and the cards render inline
and in the entity show timeline.

### Permissions

Three permissions in `AdminLteRbacSeeder` and a backfill migration so
`php artisan migrate` alone on an upgraded install keeps the Live Chat menu:

- `chat.view` — use chat, see public channels, your DMs, presence. Given to
  `admin`, `support`, `sales`, `staff`.
- `chat.manage` — archive, member add or remove, inbox operator actions.
  Implies `chat.view`.
- `chat.create_channel` — create a new channel. Given to staff roles alongside
  `chat.view`.

`config/adminlte.php` and `routes/admin/config.php` gate on `permission:chat.view`,
with inbox operator actions additionally policy gated via `ChatConversationPolicy`.
The customer widget is guest token scoped, not permission gated.

## Global Search

One permission-aware search box across the whole panel. Press **Ctrl/Cmd+K** on
any admin page for the command palette (navigation links plus live records), or
open the full grouped results page at `/admin/search`. Full reference lives in
[docs/search.md](docs/search.md).

- **Ctrl/Cmd+K palette** on every admin page: the sidebar Navigation group plus
  a Records group fetched from `GET /admin/search/typeahead`.
- **Full results page** at `/admin/search`, grouped per entity with capped
  counts and "View all" links into the matching list screen.
- **Permission-aware**: each provider names one permission, and the viewer's
  permission set is resolved once per request, so a group they cannot read is
  never built.
- **Provider-extensible**: 17 entities ship as classes in
  `app/Services/Search/Providers/`, registered in `config/search.php`. Adding
  one is a class plus a config line.
- **`throttle:search`**: both routes run on a dedicated 300/min per-user
  limiter and opt out of `throttle:admin`.

Admin/staff only. There is no client-portal global search.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## Pre-release verification — seeder smoke

Every release must be able to rebuild the database from scratch. Before
tagging a release or merging to `main`, run the seeder smoke gate locally
(it uses a disposable sqlite file and never touches your mysql `local` DB):

```bash
composer seed:smoke        # 30-60s: migrate:fresh --seed on scratch sqlite, checks rows + permissions + idempotency
php artisan test --filter SeederIntegrityTest  # 10-15s: same checks via phpunit sqlite:memory (what CI runs)
```

What it guards: missing permissions that hide menu items / return 403 (e.g. the
`modules.view`/`modules.manage` regression), non-idempotent seeders that
duplicate rows on re-run, and dummy-data minima drift (`DummyDataConfig::ROWS`).
CI runs both automatically — see `.github/workflows/ci.yml` — but running them
locally before a release catches the failure without waiting for CI.

Hook (optional):

```bash
cp scripts/pre-commit.sample .git/hooks/pre-commit && chmod +x .git/hooks/pre-commit
```

## Deprecated tables

The following snapshot tables are **retained but unused** by the current
codebase. They exist for backward compatibility with data collected before
the SNMP monitoring module replaced them:

| Table                      | Original module    | Replacement |
|----------------------------|--------------------|-------------|
| `linux_vps_snapshots`      | ssh-console (then linux-vps)      | `snmp_host_samples` / `snmp_if_samples` (monitoring connection) |
| `windows_server_snapshots` | rdp-console (then windows-server) | `snmp_host_samples` / `snmp_if_samples` (monitoring connection) |

Both tables are safe to drop after **2 release cycles** from the
three-module-split milestone. No application code reads from or writes to
them. The schema and seed data remain in `sql/local.sql` for legacy local
development environments only.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
