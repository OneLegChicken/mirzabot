# Backend modules

Deploy this directory alongside `function.php`, including on shared hosting. No database migration or new package is required. Keep module files free of startup work so tests can load them without production credentials.

- `database.php` contains query helpers, schema compatibility and the request-local select cache.
- `configuration.php` reads and writes scoped settings through the existing PDO connection.
- `payment_settings.php` uses those settings for payment lists, confirmation rules and gateway tutorials.
- `subscriptions.php` maps panel and invoice states, filters services and maintains snapshots.
- `backup_artifacts.php` provides archive, dump and encrypted delivery helpers. Only the scheduled backup entry point loads this file. Scheduling, status reporting and cleanup stay in `cronbot/backupbot.php`.

Existing callers load `function.php` as before. Run `php .github/tests/backend.php` with PDO SQLite to test the modules independently.
