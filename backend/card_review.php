<?php
require_once __DIR__ . '/audit_schema.php';
require_once __DIR__ . '/card_risk.php';
require_once __DIR__ . '/card_scan.php';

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
    $extra = [];
    foreach (cardRiskFields() as $key=>[$default]) {
        $extra[$key] = (int)config_get('pay','card_' . $key,$default);
    }
    $minimum = max(1, (int)config_get('pay','card_minimum',1));
    $extra['regular'] = max($minimum+1,$extra['regular']);
    $extra['trusted'] = max($extra['regular']+1,$extra['trusted']);
    return $extra + [
        'mode' => config_get('pay', 'card_enabled', config_get('pay', 'autoconfirmcart')) !== 'onauto' ? 'off'
            : (config_get('pay', 'card_scope') === 'all' ? 'all' : 'returning'),
        'minutes' => max(1, (int) config_get('pay', 'card_minutes', config_get('setting', 'timeauto_not_verify', 15))),
        'minimum' => $minimum,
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
    $current = cardPolicy();
    foreach (cardRiskFields() as $key=>[$default,$min,$max]) {
        $value = $input[$key] ?? $current[$key];
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]{1,10}$/D',(string)$value)
            || (int)$value < $min || (int)$value > $max) return false;
        $values[$key] = (int)$value;
    }
    foreach (['minutes'=>1440, 'minimum'=>1000, 'maximum'=>2147483647, 'daily'=>100, 'pending'=>100] as $key=>$max) {
        $v = $input[$key] ?? null;
        if ((!is_string($v) && !is_int($v)) || !preg_match('/^\d{1,10}$/D', (string)$v)
            || (int)$v > $max || (int)$v < ($key === 'maximum' ? 0 : 1)) return false;
        $values[$key] = (int)$v;
    }
    if ($values['regular'] <= $values['minimum'] || $values['trusted'] <= $values['regular']) return false;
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
        foreach (array_chunk(['mode'=>$input['mode']] + $values, 7, true) as $chunk) {
            cardAudit($db, $actor, 'policy', 0, json_encode($chunk));
        }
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
    return !cardRestricted($db,$user);
}

function cardRestricted(PDO $db, string $user): bool
{
    return (bool)cardQuery($db,"SELECT 1 FROM payment_report p WHERE p.id_user=? AND ".cardRestrictedWhere()." LIMIT 1",[$user])->fetchColumn();
}

function cardRestrictedWhere(): string
{
    return "p.Payment_Method='cart to cart'
        AND (p.receipt_review='fraud' OR ((p.payment_Status='reject' OR p.receipt_risk IN ('reference','similar','duplicate','mismatch','surge')) AND NOT EXISTS (
            SELECT 1 FROM payment_report m WHERE m.id_user=p.id_user AND m.id>=p.id
            AND COALESCE(m.delivery_updated_at,0)>=COALESCE(p.delivery_updated_at,0)
            AND m.Payment_Method='cart to cart' AND m.receipt_origin='manual'
            AND m.payment_Status='paid' AND m.fulfillment_status='fulfilled')))";
}

function cardRestrictedList(PDO $db,int $offset): array
{
    return cardQuery($db,"SELECT DISTINCT p.id_user FROM payment_report p WHERE ".cardRestrictedWhere().
        " ORDER BY p.id_user LIMIT 11 OFFSET ".max(0,$offset))->fetchAll(PDO::FETCH_COLUMN);
}

function cardReport(PDO $db,array $l): string
{
    $totals = cardQuery($db,"SELECT
        SUM(CASE WHEN receipt_review='pending' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN receipt_review='verified' THEN 1 ELSE 0 END) AS verified,
        SUM(CASE WHEN receipt_review='fraud' THEN 1 ELSE 0 END) AS fraud,
        SUM(CASE WHEN receipt_origin='hold' AND payment_Status='waiting' THEN 1 ELSE 0 END) AS held,
        SUM(CASE WHEN receipt_risk IS NOT NULL AND payment_Status='waiting' THEN 1 ELSE 0 END) AS flagged
        FROM payment_report WHERE Payment_Method='cart to cart'")->fetch(PDO::FETCH_ASSOC);
    $lines = [];
    foreach ($totals as $key=>$total) $lines[] = $l[$key].' '.number_format((int)$total);
    return implode(' · ',$lines);

}

// Serialize claims per customer. Do not contact a provider inside the transaction.
function cardAutoClaim(PDO $db, int $id, int $now, string $label, ?string &$alert = null): ?array
{
    panelAccessSchema($db);
    $alert = null;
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
        if (!$received || $now < $received + $wait || $policy['mode'] === 'off') return null;
        if ($now >= $received + $wait + 3600 || !card_autoconfirm_allowed($uid)
            || !ctype_digit((string)$p['price']) || (int)$p['price'] <= 0
            || !cardHistoryAllows($db,$uid,$policy)) {
            cardQuery($db,"UPDATE payment_report SET receipt_origin='hold' WHERE id=?",[$id]);
            $db->commit();
            clearSelectCache('payment_report');
            return null;
        }
        if (($policy['similarity'] || $policy['ocr']) && $p['receipt_scan']==='queued'
            && $p['receipt_file_id'] && $p['receipt_file_unique_id']) return null;
        $reason = cardRiskReason($db,$p,$policy,$now);
        if ($reason !== null) {
            if ($reason === 'pending') return null;
            cardQuery($db,"UPDATE payment_report SET receipt_origin='hold',receipt_risk=? WHERE id=?",[$reason,$id]);
            cardAudit($db,'cron','hold',$id,'customer=' . $uid . ' reason=' . $reason);
            $db->commit();
            $alert = $reason;
            clearSelectCache('payment_report');
            return null;
        }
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

function cardViewReceipt(PDO $db,int $id): ?array
{
    return cardReceipt($db,$id) ?? (cardQuery($db,"SELECT * FROM payment_report WHERE id=?
        AND Payment_Method='cart to cart' AND receipt_origin='hold' AND payment_Status='waiting'",[$id])->fetch(PDO::FETCH_ASSOC) ?: null);
}

function cardQueue(PDO $db, string $state, int $offset, int $size = 5): array
{
    if (in_array($state,['held','flagged'],true)) {
        $filter = $state==='flagged' ? ' AND receipt_risk IS NOT NULL' : '';
        return cardQuery($db,"SELECT * FROM payment_report WHERE Payment_Method='cart to cart'
            AND payment_Status='waiting' AND receipt_origin='hold' $filter ORDER BY id DESC LIMIT "
            . ($size+1) . ' OFFSET ' . max(0,$offset))->fetchAll(PDO::FETCH_ASSOC);
    }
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
