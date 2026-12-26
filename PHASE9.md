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

## Phase 9.2 · Custom subscription builder

In Modern view, choose **Buy → server → Custom plan**. The builder also opens on the existing custom-only route when the store has no preset products. It uses each server’s existing per-agent limits, daily rate and price per GB. Fixed products, renewals and bulk orders keep their existing flows.

Choose a duration and traffic allowance, or adjust either by one or ten units. The summary shows the base price, best eligible automatic discount, final price, wallet balance and any shortfall for prepaid accounts. Refresh recalculates the quote. Manual entry remains available for exact values.

**Review invoice** continues to username selection if required, then the regular invoice and optional coupon step. A preview never reserves campaign budget or charges a wallet. If the total changes before review, check the revised price and press Review again. The builder and its invoice share a 15-minute window from opening, subject to the existing inactivity timeout. Restart with `/buy` after expiry.

Run `php .github/tests/promotions.php` for the simulated builder and checkout tests. On a staging bot, check the minimum and maximum buttons, both username modes, manual entry and a price change before confirmation. Verify that only one invoice can be confirmed per builder session.
