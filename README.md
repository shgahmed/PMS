# CPMS — Property Management System

Laravel 12 + Inertia/Vue app for rental operations, construction projects, and shared finance/admin (Core).

## Modules

| Module | Flag | Default | Role |
|--------|------|---------|------|
| **Core** | always on | — | Users, roles, expenses, purchasing, inventory, payroll, ledger, vault, approvals |
| **Rental** | `MODULE_RENTAL` | `true` | Buildings, units, tenants, leases, billing, meters, complaints, portal |
| **Construction** | `MODULE_CONSTRUCTION` | `false` | Projects, BOQ/budget, materials, work orders, quality, handover → Rental |

Set flags in `.env` (see `.env.example`).

## Local setup

```bash
composer install
cp .env.example .env
php artisan key:generate
# configure DB_* then:
php artisan migrate --seed
npm ci && npm run build
php artisan serve
```

Optional demo data (when modules are on):

```bash
php artisan db:seed --class=Database\\Seeders\\DemoDataSeeder
```

## Tests

```bash
php artisan test
# or
./vendor/bin/phpunit
```

PHPUnit forces `MODULE_CONSTRUCTION=true` (see `phpunit.xml`).

## Docs

- Construction process flow (Bangla): `docs/Construction_Module_Process_Flow_Bangla.docx`

## Notes

- Owner role bypasses permission checks (`Gate::before`).
- Operating-budget approvals cannot be unapproved after apply — submit a new revision instead.
- Ledger: expenses, petty cash, and Rental bills/payments/deposits auto-post. Payroll & salary advances post via the Staff & Salary expense. Cheque register tracks clearing; bounce reverses the linked rent receipt.
- Tenant `phone` must be unique (portal OTP refuses ambiguous numbers).
- Portal online pay: `PORTAL_PAYMENT_URL` + signed return. Demo auto-settles with `PORTAL_PAYMENT_AUTO_SETTLE=true` (turn off for live webhooks).
