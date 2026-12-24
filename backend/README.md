# Backend modules

Deploy this directory alongside `function.php`, including on shared hosting. No database migration or new package is required. Keep module files free of startup work so tests can load them without production credentials.

- `database.php` contains query helpers, schema compatibility and the request-local select cache.
- `configuration.php` reads and writes scoped settings through the existing PDO connection.
- `payment_settings.php` uses those settings for payment lists, confirmation rules and gateway tutorials.
- `subscriptions.php` maps panel and invoice states, filters services and maintains snapshots.
- `backup_artifacts.php` provides archive, dump and encrypted delivery helpers. Only the scheduled backup entry point loads this file. Scheduling, status reporting and cleanup stay in `cronbot/backupbot.php`.

## Payment processing

- `payment_gateways.php` handles provider requests and fees.
- `payment_orders.php` handles balances, discounts, order links and payment claims.
- `payment_fulfillment.php` coordinates delivery and retries using the existing root-level payment helpers.

## Notifications and panel integrations

- `service_notifications.php` prepares service messages and WireGuard files. `botapi.php` loads `telegram_messages.php` for message splitting and API wrappers. The transport stays in `botapi.php`.
- `panel_settings.php` handles panel errors, protocol checks and subscription URLs. Deploy both `panels/PanelAccounts.php` and `panels/PanelRenewals.php` with `panels.php`. They provide the existing `ManagePanel` methods and preserve the driver context.

## Background jobs

`cron_registration.php` manages crontab entries. The dispatcher loads `cron_schedule.php` for schedule matching and `cron_slots.php` for host concurrency limits. Keep the existing `cronbot/run.php` entry point. Jobs still run in the dispatcher scope.

Existing callers load `function.php` as before. Run `php .github/tests/backend.php` with mbstring and PDO SQLite to test the modules independently.
