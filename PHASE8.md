# Promotions and loyalty

The owner can open Settings → Promotions in the web panel or the discount code menu → Promotions in a private Telegram chat. The Telegram command is `/promo`. Campaigns are created paused. Changes are logged in the panel audit history. Pause and replace a rule to revise its terms without rewriting historical results.

## First campaign

1. Enter a title, percentage and audience. Choose **all** and weekdays **45** for Thursday and Friday in Tehran. Sunday is 0, Saturday is 6. Leave weekdays blank for every day.
2. Optionally enter a Jalali start and exclusive end such as `1405/10/01 12:00`. Product and server filters use codes, the customer filter uses a Telegram ID. Blank filters match all.
3. Set the per-order discount cap, minimum selling price, daily and total budgets in toman, and per-customer usage limit. Zero means unlimited for caps. Floors only constrain the campaign itself. A higher independent offer may still win.
4. Save with your current password and configured second factor. Preview by Telegram ID, product code, panel code, operation and optional date, including the draft. The simulator compares automatic and personal rates without consuming budget or applying a typed coupon. Confirm the audience and limits before enabling.
5. Review held discounts separately from completed revenue and savings. Daily budget is reserved on the Tehran date of checkout. Existing reservations survive a pause or expiration. Failed or cancelled orders release their reservation. Check the order before investigating a stuck hold.

## Telegram examples

Send each line separately. The final two fields of the test command are optional.

```text
/promo new Weekend|all|10|0|0|45
/promo new Welcome|first|10
/promo new Renewal|renew|5
/promo new Bronze|loyal|3|3
/promo new Silver|loyal|5|5
/promo new Gold|loyal|8|10
/promo new Diamond|loyal|12|20
/promo new Return|inactive|10|0|30
/promo test 123456|P1|S1|buy|draftID|1405/10/01 12:00
```

Open the help button for the positional field order. Inactive means days since the latest qualifying paid purchase or renewal. The optional notification flag is off by default. With it enabled the existing half-hour cleanup job scans up to 100 users per campaign per run and attempts at most 20 messages overall. A recipient is claimed before sending, so delivery failures are not automatically retried. Offers remain subject to availability at checkout.

## Scope and safeguards

Standard Telegram purchases and renewals use the largest available saving across coupons, personal percentages, renewal incentives and campaigns. Higher priority breaks ties between campaigns. Payment-method cashback is separate. Bulk sales, the mini app, administrative orders and add-ons retain their existing pricing. Customers with older confirmation buttons must request a new invoice.

Tables are initialized by the first campaign change. Use transactional InnoDB tables and include promotion_orders, promotion_notices and config in backups. Run `php .github/tests/promotions.php` for the isolated tests. The integration workflow checks concurrent MySQL sessions.
