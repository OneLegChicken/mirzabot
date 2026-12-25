<div align="center">

# 🤖 Mirza Bot (OneLegChicken fork)

### A Telegram bot for selling VPN services, with fully automated config creation.
---
</div>


> **Modified by OneLegChicken on 2026-12-23.** Based on [MirzaBot](https://github.com/mahdiMGF2/mirzabot). See [AGPLv3 or later](LICENSE), [additional terms](NOTICE) and [fork changes](#changes-in-this-fork).

The bot offers /about and /source in private chat. Refresh bot commands from the admin menu for existing installations. Git archives embed the source revision. For manual deployments set MIRZA_SOURCE_URL to a public HTTPS link to the complete deployed source, including local changes. Verify the link in the bot and panel after deployment.

## Admin panel security

Serve the panel over HTTPS. If a reverse proxy terminates TLS, configure the trusted web server to set PHP's HTTPS flag. The panel sets HSTS for one year on HTTPS responses. The first successful password check creates the `panel_sessions` and `panel_factors` tables if needed. Allow table creation on first use. Existing panel sessions must sign in again after this update.

Go to **Settings → Security** to enroll each administrator separately. Enter your current password, add the displayed key to an authenticator app as a time-based account (SHA-1, six digits, 30 seconds), and store the recovery code offline. Confirm with a fresh code within ten minutes. After enrollment, wait for the next code to sign in. The server and phone clocks must be synchronized.

If you lose your authenticator, enter your password and single-use recovery code at login. This disables 2FA and revokes existing sessions. Enroll again immediately. Keep the recovery code separate from your password.

For independent encryption of authenticator secrets, set `MIRZA_PANEL_2FA_KEY` in the PHP environment to a stable, private random value of at least 32 bytes **before enrollment**. Back it up separately. Without this setting the panel derives its encryption key from the bot token. Changing the active key or rotating that token when used as the fallback requires recovery codes or disabling and re-enrolling 2FA beforehand.

Settings → Security lists active sessions and lets you revoke one or all others. Sessions expire after 30 minutes idle or 12 hours total, or earlier if the host removes session data. Changing your password or 2FA signs out all panel sessions. These controls apply to the web panel only.

### Panel permissions and audit log

**Upgrade notice.** The configured owner (the administrator matching `$adminnumber`) retains full panel access. All other existing and new administrators initially have only their own appearance and security settings. Check the owner ID before upgrading. The first panel use creates `panel_permissions` and `panel_audit`. Allow database table creation for this upgrade.

The owner can open **Settings → Permissions** to grant individual administrators access to records, customer blocking, balance credits, customer groups, the catalog or bot content. Record access includes customer details, invoices, services, payments and dashboard totals. Blocking, credits and group changes also require record access. System information, backups, audit history and delegation are owner-only. Confirm changes with your password and a fresh authenticator code if enabled. Saving revokes that administrator’s current sessions. Clear all boxes to withdraw delegated access.

These grants govern only the web panel. They do not change Telegram roles, API access or the eligibility requirement of an existing administrator account. Removing an administrator through the bot also clears that administrator’s panel grants, sessions and enrolled factor.

**Settings → Audit log** lists events in UTC. Filter by exact admin ID, target ID, event or result (for example `customer.credit` and `success`). The log covers login attempts, sign-outs, security changes, permission denials, delegation, customer changes, catalog edits, bot content updates and backup recipient changes. Entries can include IP addresses, IDs, credited amounts and changed permissions. Passwords, session cookies, recovery codes and form bodies are excluded. The viewer shows the last 90 days. Older rows are pruned on successful panel login. Restrict database and backup access. This database log is not tamper-proof and does not track general bot activity.

## Card receipt review

Before upgrading, back up the database, pause payment processing and run the existing schema updater (`db/bootstrap.php`) with the new files before resuming the bot and cron. Review Settings → Receipt review as the panel owner or open تأیید خودکار کارت به کارت in the private Telegram administrator menu.

- New installations start off. Existing installations inherit the previous switch and delay. An enabled legacy switch starts in **برای همه به جز خرید اول**. Choose **برای همه** explicitly to include new customers. The separate offline cryptocurrency switch in web settings retains its previous value and delay.
- Defaults are 15 minutes on new installations, one verified purchase in returning mode, two approvals per customer in a rolling 24 hours and one pending review. The legacy maximum includes fees. Zero removes only that global ceiling. Tier and rolling limits still apply. The cron job skips receipts more than an hour past the timer.
- Only completed paid purchases with recorded manual approval, verified review or recognized gateway evidence count. Wallet loads, refunds and ambiguous older records do not count. Receipts held at submission stay manual. Existing exclusions and allowlists still apply. A rejection requires a later successful manual card review.
- Timed approval releases the order or wallet credit **before bank reconciliation**. Telegram file identifiers catch reused photos but cannot detect edited images. Compare the receipt to the bank statement, then verify or mark fraud. The owner receives a Telegram notification and can also use the pending queue.
- Fraud stops future auto-approval. Blocking the user, suspending the linked service and reversing recorded wallet credit are separate confirmed actions. Reversal requires sufficient funds. If provider confirmation fails, check service status before retrying. Actions are logged in the panel audit history.

### Phase 8.1 customer club

Customers can check progress with `/loyalty`. The owner can open `/promo` for guided campaign creation, previews, membership reports, budgets and optional tier alerts. The web panel includes searchable customer, server and product selectors. [Customer club guide](PHASE8.md#phase-81-customer-club)

### Phase 8 promotions and loyalty

Open Settings > Promotions or send `/promo` in a private owner chat. Campaigns start paused. Preview prices before enabling offers. Standard Telegram purchases and renewals use one winning discount. [Campaign guide](PHASE8.md)

### Phase 7.1 payment safeguards

The schema updater adds four nullable payment fields for the scan summary, reference digest, image fingerprint and hold reason. Upgrade the worker and both administration interfaces together. Existing limits, mode and delay remain in effect alongside the new controls. Review the following defaults before restarting scheduled approvals.

| Verified purchases | Trust level | Per-receipt cap in tomans |
|---|---|---:|
| 0 | New, Everyone mode only | 50,000 |
| 1–2 | Basic | 100,000 |
| 3–9 | Regular | 300,000 |
| 10+ | Trusted | 500,000 |

- Adjust thresholds and caps in **Receipt review** or the private Telegram administrator menu. The minimum, regular and trusted thresholds must increase. Purchases and renewals (including add-ons) have independent switches. Wallet deposits start in manual mode even for trusted customers.
- Per customer, at most 500,000 tomans may be automatically approved in a rolling day and at most 300,000 may await review at once. These limits include fees. A zero tier, day or outstanding cap requires manual review. Five submitted orders within an hour trigger a volume warning. Adjust the defaults to your own risk tolerance.
- The owner can inspect flagged receipts, manual holds, restricted accounts and queue counts. Decide held payments from their original Telegram approval messages after bank reconciliation. Suspected reuse, inconsistent amount/date or unusual volume suspends automatic approval until a qualifying manual card payment is fulfilled. Confirmed fraud remains excluded.
- Image similarity uses PHP GD on Telegram JPEG photos and a 64-bit difference hash. The default threshold is four differing bits. Similar templates can trigger false positives. Edited photos can evade detection. Missing required image checks lead to manual review.
- Local OCR is opt-in. It requires Linux, PHP proc_open, /usr/bin/timeout and /usr/bin/tesseract with English and Persian language data. It checks a labeled numeric reference, a labeled amount in tomans or rials and a Gregorian or Jalali date from today or yesterday. Reference reuse detection requires extracted references. The scanner stores a digest, masked suffix and parsed fields, never the full OCR text. No external OCR service receives the images.
- The scheduled scanner handles up to four new submissions per run. It does not backfill historical photos. Incomplete mandatory checks cannot release payments. No scan confirms bank settlement.

## 📚 Contents

- [Overview](#-overview)
- [Changes in This Fork](#changes-in-this-fork)
- [Documentation](#-documentation)
- [Supported Panels](#-supported-panels)
- [Payment Gateways](#-payment-gateways)
- [Features](#️-features)
- [Installation](#-installation)
  - [Shared hosting and cPanel](#shared-hosting-and-cpanel)
  - [Ubuntu or Debian VPS](#ubuntu-or-debian-vps)
- [Command Line](#-command-line)
- [Encrypted Backups](#encrypted-backups)
- [Languages](#-languages)
- [Contributors](#-contributors)
- [License](#-license)

---

## ✨ Overview

**Mirza Bot** sells VPN subscriptions on Telegram and automates the whole flow: purchase, payment, config creation and service management.

It connects to your panels, creates configs automatically, accepts many payment methods, and comes with a **Telegram Mini App** for customers and a **web admin panel** for you.

This is the [OneLegChicken fork](https://github.com/OneLegChicken/mirzabot) of Mirza Bot, with NodeX support, DigiPay credit payments, and customer order tracking.

---

## Changes in This Fork

### Customer experience

- **My Services** has Active, Needs Renewal, and Archived filters. Opening a service and going back keeps the current filter and page. Customers can archive services that ran out of time or data and restore them to their list. The panel account and payment history are preserved.
- **Service details** group extra time and extra data on the same row. The Mini App offers the same filters and restore action as Telegram. It uses the saved status in the list and checks the panel live when a customer opens a service.
- **Service reminders** open the affected service. Customers can renew from an expiry reminder or buy extra data from a low-volume reminder when the panel and shop support it.
- **Order tracking** is available under **کیف پول → پیگیری سفارش‌ها** and from receipt confirmations. Customers can see the tracking code, amount, and progress for purchases, renewals, and wallet top-ups. Receipt review, payment approval, and delivery are shown as separate steps.

### Payments and administration

- **DigiPay credit** uses a merchant QR code and manual receipt review. Admins can set the payment range, percentage fee, and instructions from the bot. Checkout shows the wallet contribution and remaining balance. The DigiPay fee and final total appear after the customer selects DigiPay. If the total falls outside the configured range, checkout explains the limit before selection.
- **Receipt queue** shows the oldest pending card-to-card and DigiPay receipts first, with gateway, amount, order type, and waiting time. Admins can reopen newly submitted receipt photos and preview how many receipts a bulk rejection would affect. Rejected payments remain visible in order tracking.
- **Payment safeguards** notify the owner when the DigiPay QR image changes. To approve a DigiPay payment, the administrator enters the verified merchant transaction reference. Mirza accepts each reference for one payment and flags receipt photos already submitted for another order.
- **Reports** keep archived purchases in the web dashboard’s historical sales totals and charts.

### NodeX

- **Panel integration** supports creating, renewing, and managing subscriptions with a NodeX API key. NodeX and WG-Mate share a row in the **Add Panel** picker.
- **Usage reports** show the last 24 hours of traffic, average daily use over the last seven days, and an estimate of how long the remaining data will last. Admins can also see panel-wide usage, traffic sold, and the nodes with the highest traffic.
- **Subscription links** use per-service tokens for new bot-hosted NodeX links. Existing links remain valid until the customer chooses **تغییر لینک** to rotate the link.
- **Trials** are removed from Mirza’s database 72 hours after the bot marks them ended. The NodeX account stays in the panel.

---

## 📖 Documentation

The full manual is at **[mirzabot.com/docs](https://mirzabot.com/docs/)**: 61 pages in **Persian (فارسی)**. Every menu is documented with the steps the bot asks for, what each field accepts, and the errors you can get.

| Section | What it covers |
|---------|----------------|
| **شروع** (Getting started) | Requirements, server and shared-host install, CLI, updating and removing |
| **ساختار** (Structure) | Repository layout, database tables, which file does what |
| **پنل‌ها** (Panels) | Adding each panel type, protocols and inbounds, manual configs, nodes |
| **فروشگاه** (Shop) | Products, categories, trial accounts, On-Hold, bulk purchase, manual sale, renewals |
| **پرداخت** (Payments) | Card-to-card, online and crypto gateways, wallet and refunds |
| **مدیریت** (Administration) | Admin roles, feature switches, report channel, texts, forced join, web panel |
| **رشد و بازاریابی** (Growth) | Referrals, cashback, discount and gift codes, lottery, reseller system |
| **نگهداری** (Operations) | Cron jobs, backup and restore, security checklist, troubleshooting |

---

## 🧩 Supported Panels

| | |
|---|---|
| Marzban | Pasarguard |
| Marzneshin | 3x-ui (Sanaei) |
| Hiddify | Rebecca |
| Nexora | WGDashboard (WireGuard) |
| WG-Mate | MikroTik |
| IBSng | Mirza Agent |
| Manual sale | NodeX (OneLegChicken fork) |
| Ovira | |

---

## 💳 Payment Gateways

| Gateway | Type |
|---------|------|
| Card-to-card | Manual (receipt + admin approval) |
| DigiPay credit | Merchant QR, receipt upload, and manual verification |
| Variza | Automated card-to-card |
| AbanGateway | Automated card-to-card |
| Zarinpal | Online gateway |
| Aqayepardakht | Online gateway |
| IranPay | Online gateway |
| NOWPayments | Crypto |
| CubePay | Crypto |
| Offline crypto | Manual (admin approval) |
| Telegram Stars | Telegram |

---

## ⚙️ Features

**Sales**
- Automated config creation for every purchase, with QR codes
- Trial accounts, bulk purchase and On-Hold services
- Renewal, extra volume, extra time and location change

**Customers**
- Telegram Mini App
- Wallet, purchase history and service management
- Support, FAQ and tutorials
- Phone verification and forced channel join

**Growth**
- Referrals, cashback, discount and gift codes
- Lottery and wheel of fortune
- Agent / reseller system with their own bots

**Administration**
- Web admin panel in four languages
- Multiple admins with roles
- Editable bot texts and username formats
- Automatic backups, expiry reminders and reports

---

## 🚀 Installation

### Shared hosting and cPanel

Download the **0.9.12 hosting bundle** from GitHub Releases. It includes Composer dependencies and a browser installer, so you can set it up through cPanel without SSH or Composer. [Download `mirzabot-host-0.9.12.zip`](https://github.com/OneLegChicken/mirzabot/releases/download/0.9.12/mirzabot-host-0.9.12.zip) · [Release and SHA-256 checksum](https://github.com/OneLegChicken/mirzabot/releases/tag/0.9.12)

1. Create a dedicated subdomain such as `bot.example.com` with an empty document root and a working HTTPS certificate. Select **PHP 8.5.4 or later in the 8.5 series**, or **PHP 8.4.27 or later in the 8.4 series**, for that subdomain. The installer checks the PHP extensions and `.htaccess` support. Keep your website in its existing document root. [cPanel MultiPHP Manager](https://docs.cpanel.net/cpanel/software/multiphp-manager-for-cpanel/)
2. Use **Database Wizard** to create a MySQL or MariaDB database and a user with privileges on that database. Keep the full names including any cPanel prefixes. [cPanel Database Wizard](https://docs.cpanel.net/cpanel/databases/database-wizard/)
3. Upload the `mirzabot-host-0.9.12.zip` release asset through **File Manager**. Extract it into the bot subdomain’s document root so `index.php`, `.htaccess`, `install/`, and `vendor/` are directly in that directory. Remove the uploaded ZIP after extraction. [cPanel File Manager](https://docs.cpanel.net/cpanel/files/file-manager/)
4. Open `https://bot.example.com/install/`. Complete the checks, then enter the database details, BotFather token, and numeric Telegram admin ID. The wizard creates the tables and registers the Telegram webhook.
5. If the wizard shows a **Cron Jobs** step, add the commands it displays in cPanel. Use the PHP CLI option with the host’s compatible PHP binary when available. Finish setup and remove the temporary cron test entry if you created one. [cPanel Cron Jobs](https://docs.cpanel.net/cpanel/advanced/cron-jobs/)
6. Send `/start` to your bot. Open `https://bot.example.com/panel/` for the web admin panel.

Scheduled encrypted backups require a host that lets the PHP cron job run `age`. See [Encrypted Backups](#encrypted-backups) for recovery-key setup and host requirements.

### Ubuntu or Debian VPS

| | |
|---|---|
| **Server** | A clean Ubuntu 22.04 / 24.04 / 26.04 or Debian 12 / 13 |
| **Domain** | A domain pointed to the server's IP |
| **Stack** | PHP 8.5.4+ (or 8.4.27+), Apache, MySQL / MariaDB and SSL, installed by the script |

> 💡 Start from a fresh server with no web server, database or panel on it.

Run the installer as **root** on the VPS.

```bash
curl -fL -o install.sh https://raw.githubusercontent.com/OneLegChicken/mirzabot/main/install.sh && bash install.sh
```

Select **[1] Automatic** for the latest tagged release. Select **[3] Feature (main)** when you want the latest commit on this fork’s `main` branch.

After the first install, open the same menu any time with `mirza`:

```
1) Install          4) Update PHP       7) Migrate Free → Pro
2) Update           5) Renew SSL        8) Help
3) Remove           6) Backup database  9) Import database
10) Rollback        11) Update system
                                        0) Exit
```

---

## 💻 Command Line

The menu items can also run directly, which is handy for scripts.

| Command | What it does |
|---------|--------------|
| `mirza install` | Install the bot |
| `mirza update` | Update the bot |
| `mirza rollback` | Restore the previous app files using the current database |
| `mirza update-system` | Update Ubuntu or Debian packages separately |
| `mirza remove` | Remove the bot and its services |
| `mirza update-php` | Upgrade PHP to the required version |
| `mirza renew` | Renew the SSL certificate |
| `mirza backup` | Back up the database and send it to Telegram |
| `mirza import` | Import a database from an SQL file (beta) |
| `mirza migrate` | Migrate Free → Pro |

| Option | Description |
|--------|-------------|
| `--token` | Telegram bot token |
| `--admin` | Admin chat ID |
| `--domain` | Domain, e.g. `bot.example.com` |
| `--db-user` / `--db-pass` | Database username and password |
| `--version` | A specific release, e.g. `0.9.1` |
| `--channel` | `release`, `beta` or `auto` |
| `-h`, `--help` | Show help |

```bash
mirza install --version 0.9.12
mirza update --channel release
```

The installer shows the source branch or tag and commit before downloading an update. Installations made with an older installer show an unknown source until the next update. Use **Feature** or `--channel beta` when the fork has no tagged release.

A successful update keeps the previous app files for **Rollback**. Rollback uses the current database and carries over the live configuration and agent data. Take a database backup before updating across versions with schema changes.

---


## Encrypted Backups

Mirza sends only encrypted `.age` backup files to Telegram. This applies to scheduled database and agent backups in the report chat and manual backups from **[6] Backup database**. Until encryption is configured, scheduled delivery is skipped and a manual SQL backup stays under `/root` with owner-only permissions.

### Enable automatic encrypted backups

1. Sign in as the bot owner and open **Web Panel → Settings → Backups**.
2. Choose **Generate and download recovery key**. Your browser downloads `mirza-backup.key` directly to your computer.
3. Select the downloaded file again. The browser checks that it matches this download locally. The check resets on reload. For a key you already have, use `age-keygen -y mirza-backup.key` locally and paste only the public key.
4. Confirm that you saved the key and choose **Save backup settings**. Mirza keeps the public key in the database and prepares [age](https://age-encryption.org/) automatically when a backup or restore needs it. Scheduled backups continue using the configured Telegram report chat.

To use the same recovery key on another VPS or cPanel host, copy the `age1…` public key from the first panel to the second one. You can also find it in the downloaded file's `# public key:` line. Keep a secure copy of the private key on your computer. An existing native age public key can be entered in the same form.

The VPS installer uses the system package manager to install `age` automatically for manual backups and restores. Scheduled backups can use the installed program or a verified download on Linux x86-64 and ARM64. Shared hosting must allow the PHP cron job to run executables and make the HTTPS download when needed. Existing recipient files remain supported.

The latest scheduled run shows its completion time in UTC and whether Telegram accepted delivery. It is historical and can predate a key change. If no result appears, check the cron schedule and report chat. After each key change, keep the old key and test the next database backup with the new key.

### Move and restore a backup

Transfer the `.sql.age` file as-is between machines or store it encrypted. Choose a backup from a source you trust, and test the restore on a separate database before overwriting a live database.

- **Keep the private key on your computer.** Decrypt locally, then import `restore.sql` using cPanel/phpMyAdmin or Mirza's **[9] Import database**. Transfer the decrypted SQL over a private channel and remove temporary copies when you finish.

  ```bash
  age --decrypt --identity mirza-backup.key --output restore.sql mirza_backup_example.sql.age
  ```

- **Restore on a trusted VPS.** Copy the encrypted backup and make the key file available temporarily in a private directory. In **[9] Import database**, select the `.sql.age` file and enter the key file's path. Mirza decrypts and verifies the full file before importing, then removes its temporary SQL file. Remove your temporary copy of the key afterward.

Agent archives use the same private key. Decrypt them to their original `.zip` or `.tar.gz` format. Keep the key that matches each backup if you rotate keys. Earlier Telegram backups keep their original format.

## 🌍 Languages

The bot and the web panel are fully translated into:

🇮🇷 Persian (فارسی) · 🇬🇧 English · 🇷🇺 Russian (Русский) · 🇨🇳 Chinese (中文)

---

## 👥 Contributors

<a href="https://github.com/OneLegChicken/mirzabot/graphs/contributors">
  <img src="https://contrib.rocks/image?repo=OneLegChicken/mirzabot" alt="Contributors"/>
</a>

---

## 📄 License

Copyright (C) 2025 [MirzaBot](https://github.com/mahdiMGF2/mirzabot) and contributors.

This repository is a [modified fork maintained by OneLegChicken](https://github.com/OneLegChicken/mirzabot). The upstream project is licensed under the [GNU AGPL v3](LICENSE) or any later version, with additional terms in [NOTICE](NOTICE).

- **Attribution.** Keep the `NOTICE` file in every copy. Both the web panel footer and the bot’s `/about` message must credit [MirzaBot](https://github.com/mahdiMGF2/mirzabot) and link to that upstream repository.
- **Modifications.** Clearly identify modified versions and include a relevant modification date. Give credit to the original authors even if you rename the project.
- **Names.** Apart from the required attribution, the upstream terms grant no permission to use **MirzaBot** or **Mirza** for publicity, as trademarks, or to sell copies of the software or services based on it.
- **Source access.** If you run a modified version, prominently offer every remote user free access to the complete corresponding source of the version they use, including your changes. In this fork, users can send `/source` in a private chat or follow the source link in the web panel footer.

---

<div align="center">

📖 [Documentation](https://mirzabot.com/docs/) 

</div>

## NodeX and DigiPay regression tests

Run `php .github/tests/regression.php` from the repository root with PHP 8.3 or 8.5, mbstring and PDO SQLite. Use a source checkout because the hosting ZIP excludes development files.

The suite runs offline with test settings and an in-memory database. It checks NodeX aliases, subscription links, service IDs and statuses, plus DigiPay checkout, translations and receipt approval. Live provisioning, Telegram delivery and MySQL locking need separate integration tests.

[GitHub Actions](https://github.com/OneLegChicken/mirzabot/actions/workflows/regression.yml) runs syntax checks and the suite on pull requests into main and pushes to main. Use **Run workflow** to repeat the checks manually.

### Isolated purchase integration test

Open [DigiPay to NodeX](https://github.com/OneLegChicken/mirzabot/actions/workflows/integration.yml) and choose **Run workflow**. The same test runs on pull requests into main and pushes to main. For a local run, start Docker with Linux containers and Compose v2, then run `bash .github/integration/run.sh` from the repository root in Bash or WSL.

The build downloads PHP and MySQL images. During the test, both containers share a loopback-only network. No production config, API keys, host database or Telegram connection is required. MySQL stores synthetic data in memory and the runner removes the containers on exit.

The scenario seeds unpaid orders, links invoices, checks terms and cancellation, submits and replaces receipt photos, verifies administrator approval, and delivers a subscription using the real NodeX HTTP client. It checks repeat delivery, link rotation rollback and removal. A local HTTP server simulates NodeX and an in-memory inbox captures messages. This exercises the application functions directly. Telegram webhook routing, QR scanning and live merchant settlement are outside the test.

### Security checks

[Security checks](https://github.com/OneLegChicken/mirzabot/actions/workflows/security.yml) runs on main pushes, pull requests into main, weekly and on demand. It checks Composer advisories, scans the current source snapshot with Gitleaks, and exercises session handling, webhook credentials and installer defaults. Dependabot proposes Composer and GitHub Actions updates for review.

Run `php .github/tests/security.php` in a clean source checkout and `python3 .github/tests/panel_session.py` with PHP CLI and PDO SQLite on PATH. The login test uses a temporary local site, an isolated SQLite file and a randomly generated administrator password. It checks headers, session expiration, revocation, two-factor login, code reuse and recovery. Keep the tracked config.php template unconfigured. Apply credentials only to the installed copy. Set MIRZA_TOKEN in your local shell before using the example curl commands, and keep it out of source control.

Serve the panel and installer over HTTPS. The Apache access rules require .htaccess support. On other servers, configure equivalent restrictions for internal files, local credentials, backups and repository metadata. Keep application logs outside the document root.
