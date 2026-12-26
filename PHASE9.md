# Telegram customer views

## Phase 9.0

The owner can choose the main menu in **Settings → Telegram menu** or with `/dashboard` in a private bot chat. Classic keeps the existing keyboard. Modern uses Telegram rich messages. Customer choice starts in Modern and remembers `/classic` or `/modern` for each user. Use `/menu` to return home.

## Phase 9.1

The same mode applies to the following customer pages. No new settings or database migration are required.

| Command | Modern view |
| --- | --- |
| `/account` | Account type, registration, referrals, successful payment count, wallet, language and order tracking. The account shortcut follows the wallet button visibility setting. |
| `/wallet` | Balance, top-up, code redemption and the three most recent eligible payments. Tap a payment to open the existing order tracker. |
| `/services` | Filter subscriptions, search, navigate pages, or inspect a plan, expiry and remaining quota. Unlimited plans omit the progress bar. |
| `/loyalty` | Current discount, qualifying purchases and renewals, paid campaign savings and progress to the next tier. Refreshing this page does not trigger a tier-up notification. |

The customer menus use the installed Persian, English, Russian and Chinese language packs. Existing checkout and service permissions still apply. Manual delivery, passwords and QR replies keep their existing formats. A rejected rich layout falls back to the existing text view.

### Verification

Run `php .github/tests/promotions.php` to exercise the screens with SQLite fixtures and a simulated Telegram API. Before rolling out Modern, verify the following with a test account on a staging bot.

1. Open each command and follow the buttons back to the dashboard. Verify the wallet amounts against the order tracker.
2. Open a filtered subscription page, select a service, refresh it and return to the same page. Check both limited and unlimited plans.
3. Refresh the club view twice. Verify that progress is unchanged and no messages are sent to other customers.
4. Switch to Classic and reopen the menu. Verify that the saved choice survives another visit.
