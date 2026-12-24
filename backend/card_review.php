<?php
require_once __DIR__ . '/audit_schema.php';

function cardQuery(PDO $db, string $sql, array $params = []): PDOStatement
{
    $q = $db->prepare($sql);
    $q->execute($params);
    return $q;
}

function cardLock(PDO $db): string
{
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function cardPolicy(): array
{
    return [
        'mode' => config_get('pay', 'card_enabled', config_get('pay', 'autoconfirmcart')) !== 'onauto' ? 'off'
            : (config_get('pay', 'card_scope') === 'all' ? 'all' : 'returning'),
        'minutes' => max(1, (int) config_get('pay', 'card_minutes', config_get('setting', 'timeauto_not_verify', 15))),
        'minimum' => max(1, (int) config_get('pay', 'card_minimum', 1)),
        'maximum' => max(0, (int) config_get('pay', 'card_maximum', 0)),
        'daily' => max(1, (int) config_get('pay', 'card_daily', 2)),
        'pending' => max(1, (int) config_get('pay', 'card_pending', 1)),
    ];
}

function cardAudit(PDO $db, string $actor, string $action, int $id, string $detail = ''): void
{
    cardQuery($db, "INSERT INTO panel_audit (occurred,actor,event_name,outcome,subject,detail,address)
        VALUES (?,?,?,'success',?,?,?)", [time(), $actor, 'receipt.' . $action, (string)$id, $detail, '']);
}

function cardSavePolicy(PDO $db, array $input, string $actor): bool
{
    if (!in_array($input['mode'] ?? null, ['off', 'returning', 'all'], true)) return false;
    if (isset($input['offline']) && !in_array($input['offline'], ['onauto','offauto'], true)) return false;
    $values = [];
    foreach (['minutes'=>1440, 'minimum'=>1000, 'maximum'=>2147483647, 'daily'=>100, 'pending'=>100] as $key=>$max) {
        $v = $input[$key] ?? null;
        if ((!is_string($v) && !is_int($v)) || !preg_match('/^\d{1,10}$/D', (string)$v)
            || (int)$v > $max || (int)$v < ($key === 'maximum' ? 0 : 1)) return false;
        $values[$key] = (int)$v;
    }
    panelAccessSchema($db);
    $db->beginTransaction();
    try {
        config_set('pay', 'card_enabled', $input['mode'] === 'off' ? 'offauto' : 'onauto');
        if ($input['mode'] !== 'off') config_set('pay', 'card_scope', $input['mode']);
        foreach ($values as $key=>$number) {
            config_set('pay', 'card_' . $key, $number);
        }
        if (isset($input['offline'])) {
            config_set('pay','autoconfirmcart',$input['offline']);
            $values['offline'] = $input['offline'];
        }
        cardAudit($db, $actor, 'policy', 0, json_encode(['mode'=>$input['mode']] + $values));
        $db->commit();
        return true;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

// A paid flag alone is insufficient. Wallet loads, refunds and legacy rows with
// unknown provenance cannot establish a history of successful purchases.
function cardVerifiedCount(PDO $db, string $user): int
{
    return (int)cardQuery($db, "SELECT COUNT(*) FROM payment_report p WHERE id_user=?
        AND payment_Status='paid' AND fulfillment_status='fulfilled' AND price>0
        AND delivery_order_amount>0 AND order_type IN ('buy','extend_user','extra_time_user','extra_user')
        AND ((Payment_Method='cart to cart' AND (receipt_origin='manual' OR receipt_review='verified'))
          OR (receipt_origin='gateway' AND Payment_Method IN ('Star Telegram','aqayepardakht','Currency Rial 1',
              'Currency Rial 2','AbanGateway','nowpayment','variza','zarinpal'))
          OR (Payment_Method='DigiPay credit' AND EXISTS
            (SELECT 1 FROM digipay_verified_transaction d WHERE d.payment_id=p.id)))", [$user])->fetchColumn();
}

function cardAmount(array $p): int
{
    return max((int)$p['price'] + max(0, (int)$p['fee_amount']), (int)$p['gross_amount']);
}

function cardDuplicate(PDO $db, array $p): bool
{
    foreach (['file:' => 'receipt_file_id', 'unique:' => 'receipt_file_unique_id'] as $prefix=>$field) {
        if (empty($p[$field])) return true;
        if (cardQuery($db, 'SELECT 1 FROM payment_receipt_photo WHERE photo_key=UNHEX(?) AND payment_id<>? LIMIT 1',
            [hash('sha256', $prefix . $p[$field]), $p['id']])->fetchColumn()) return true;
    }
    return false;
}

function cardHistoryAllows(PDO $db, string $user, array $policy): bool
{
    if ($policy['mode'] === 'returning' && cardVerifiedCount($db, $user) < $policy['minimum']) return false;
    // A fraudulent receipt permanently excludes this account. A rejected
    // receipt requires a subsequent successful manual card review.
    return !cardQuery($db, "SELECT 1 FROM payment_report p WHERE p.id_user=? AND p.Payment_Method='cart to cart'
        AND (p.receipt_review='fraud' OR (p.payment_Status='reject' AND NOT EXISTS (
            SELECT 1 FROM payment_report m WHERE m.id_user=p.id_user AND m.id>p.id
            AND COALESCE(m.delivery_updated_at,0)>=COALESCE(p.delivery_updated_at,0)
            AND m.Payment_Method='cart to cart' AND m.receipt_origin='manual'
            AND m.payment_Status='paid' AND m.fulfillment_status='fulfilled'))) LIMIT 1", [$user])->fetchColumn();
}

// Serialize claims per customer. Do not contact a provider inside the transaction.
function cardAutoClaim(PDO $db, int $id, int $now, string $label): ?array
{
    panelAccessSchema($db);
    $db->beginTransaction();
    try {
        $lock = cardLock($db);
        $p = cardQuery($db, "SELECT * FROM payment_report WHERE id=? AND payment_Status='waiting'
            AND Payment_Method='cart to cart' AND bottype IS NULL AND receipt_origin IS NULL" . $lock, [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$p) return null;
        $uid = (string)$p['id_user'];
        $status = cardQuery($db, 'SELECT User_Status FROM user WHERE id=?' . $lock, [$uid])->fetchColumn();
        if (strtolower((string)$status) !== 'active') return null;
        config_all('pay', true);
        config_all('setting', true);
        $policy = cardPolicy();
        $received = strtotime((string)$p['at_updated']);
        $wait = $policy['minutes'] * 60;
        if (!$received || $now < $received + $wait || $now >= $received + $wait + 3600
            || $policy['mode'] === 'off' || !card_autoconfirm_allowed($uid)
            || !ctype_digit((string)$p['price']) || (int)$p['price'] <= 0
            || ($policy['maximum'] && cardAmount($p) > $policy['maximum'])
            || cardDuplicate($db, $p) || !cardHistoryAllows($db, $uid, $policy)) return null;
        $counts = cardQuery($db, "SELECT SUM(CASE WHEN receipt_auto_at>? THEN 1 ELSE 0 END) AS recent,
            SUM(CASE WHEN receipt_review='pending' THEN 1 ELSE 0 END) AS outstanding
            FROM payment_report WHERE id_user=? AND receipt_origin='auto'", [$now - 86400, $uid])->fetch(PDO::FETCH_ASSOC);
        if ($counts['recent'] >= $policy['daily'] || $counts['outstanding'] >= $policy['pending']) return null;
        $claim = cardQuery($db, "UPDATE payment_report SET payment_Status='paid', fulfillment_status='queued',
            receipt_origin='auto',receipt_auto_at=?,receipt_review='pending',delivery_updated_at=?,dec_not_confirmed=?
            WHERE id=? AND payment_Status='waiting'", [$now,$now,$label,$id]);
        if ($claim->rowCount() !== 1) return null;
        cardAudit($db, 'cron', 'auto', $id, 'customer=' . $uid . ' amount=' . cardAmount($p));
        $db->commit();
        clearSelectCache('payment_report');
        return $p;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

function cardReceipt(PDO $db, int $id, bool $lock = false): ?array
{
    return cardQuery($db, "SELECT * FROM payment_report WHERE id=? AND Payment_Method='cart to cart'
        AND receipt_origin='auto' AND payment_Status='paid'" . ($lock ? cardLock($db) : ''), [$id])->fetch(PDO::FETCH_ASSOC) ?: null;
}

function cardQueue(PDO $db, string $state, int $offset, int $size = 5): array
{
    return cardQuery($db, "SELECT * FROM payment_report WHERE receipt_origin='auto' AND Payment_Method='cart to cart'
        AND payment_Status='paid' AND receipt_review=? ORDER BY receipt_auto_at DESC,id DESC LIMIT "
        . ($size+1) . ' OFFSET ' . max(0,$offset), [$state])->fetchAll(PDO::FETCH_ASSOC);
}

function cardActions(array $p): array
{
    if ($p['receipt_review'] === 'pending') return ['verify','fraud'];
    if ($p['receipt_review'] !== 'fraud') return [];
    $actions = [];
    if (!$p['receipt_blocked']) $actions[] = 'block';
    if (!$p['receipt_reversed'] && (int)$p['receipt_credit'] > 0) $actions[] = 'reverse';
    if (!$p['receipt_suspended'] && $p['delivery_invoice_id'] && $p['fulfillment_status'] === 'fulfilled') $actions[] = 'suspend';
    return $actions;
}

function cardReview(PDO $db, int $id, string $action, string $actor, ?callable $suspend = null): bool
{
    panelAccessSchema($db);
    $db->beginTransaction();
    try {
        $p = cardReceipt($db, $id, true);
        if (!$p || !in_array($action, cardActions($p), true)) return false;
        $uid = $p['id_user'];
        $detail = 'customer=' . $uid;
        if ($action === 'verify' || $action === 'fraud') {
            if ($p['fulfillment_status'] === 'processing') return false;
            cardQuery($db, "UPDATE payment_report SET receipt_review=?,
                fulfillment_status=CASE WHEN ?='fraud' AND fulfillment_status='queued' THEN 'review' ELSE fulfillment_status END
                WHERE id=?", [$action === 'verify' ? 'verified' : 'fraud',$action,$id]);
        } elseif ($action === 'block') {
            if (cardQuery($db,'SELECT 1 FROM admin WHERE id_admin=?',[$uid])->fetchColumn()) return false;
            cardQuery($db, "UPDATE user SET User_Status='block' WHERE id=?", [$uid]);
            cardQuery($db,'UPDATE payment_report SET receipt_blocked=? WHERE id=?',[time(),$id]);
        } elseif ($action === 'reverse') {
            $amount = (int)$p['receipt_credit'];
            if (cardQuery($db,'UPDATE user SET Balance=Balance-? WHERE id=? AND Balance>=?',[$amount,$uid,$amount])->rowCount() !== 1) return false;
            cardQuery($db,'UPDATE payment_report SET receipt_reversed=? WHERE id=?',[time(),$id]);
            $detail .= ' amount=' . $amount;
        } elseif ($action === 'suspend') {
            $invoice = cardQuery($db,'SELECT * FROM invoice WHERE id_invoice=? AND id_user=?' . cardLock($db),
                [$p['delivery_invoice_id'],$uid])->fetch(PDO::FETCH_ASSOC);
            if (!$invoice || !$suspend) return false;
            try {
                if (!$suspend($invoice)) return false;
            } catch (Throwable $e) {
                error_log('Card suspension could not be confirmed for payment ' . $id);
                return false;
            }
            cardQuery($db,"UPDATE invoice SET Status='disablebyadmin' WHERE id_invoice=? AND id_user=?",[$p['delivery_invoice_id'],$uid]);
            cardQuery($db,'UPDATE payment_report SET receipt_suspended=? WHERE id=?',[time(),$id]);
        }
        cardAudit($db,$actor,$action,$id,$detail);
        $db->commit();
        foreach (['invoice','user','payment_report'] as $table) clearSelectCache($table);
        return true;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

// Credit the ledger only with positive balance movements made by this delivery.
// Record the stored balance difference, including the database's cashback rounding.
function cardCreditSnapshot(PDO $db, array $payment): ?int
{
    if (($payment['receipt_origin'] ?? '') !== 'auto') return null;
    return (int)cardQuery($db, 'SELECT Balance FROM user WHERE id=?' . cardLock($db), [$payment['id_user']])->fetchColumn();
}

function cardRecordCredit(PDO $db, array $payment, ?int $before): void
{
    if ($before === null) return;
    $credit = cardCreditSnapshot($db, $payment) - $before;
    if ($credit > 0) cardQuery($db, 'UPDATE payment_report SET receipt_credit=receipt_credit+? WHERE id=?',
        [$credit, $payment['id']]);
}

function cardSuspendInvoice(array $invoice): bool
{
    require_once dirname(__DIR__) . '/panels.php';
    $panel = new ManagePanel();
    $name = $invoice['Service_location'];
    $user = $invoice['username'];
    if (!$name || !$user) return false;
    $panel->Change_status($user, $name, true);
    return ($panel->DataUser($name, $user)['status'] ?? '') === 'disabled';
}
