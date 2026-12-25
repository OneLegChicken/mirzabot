<?php

function updatePaymentMessageId($response, $orderId)
{
    if (!is_array($response)) {
        error_log("Failed to send payment message for order {$orderId}: unexpected response");
        return false;
    }

    if (empty($response['ok'])) {
        error_log("Failed to send payment message for order {$orderId}: " . json_encode($response));
        return false;
    }

    if (!isset($response['result']['message_id'])) {
        error_log("Missing message_id for order {$orderId}: " . json_encode($response));
        return false;
    }

    update("payment_report", "message_id", intval($response['result']['message_id']), "id_order", $orderId);
    return true;
}

function deductBalance($user, $amount)
{
    global $pdo;
    if ($amount <= 0) {
        return true;
    }
    $minBalance = $user['agent'] == "n2" ? (intval($user['maxbuyagent']) != 0 ? -intval($user['maxbuyagent']) : null) : 0;
    $stmt = $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND (? IS NULL OR Balance - ? >= ?)");
    $stmt->execute([$amount, $user['id'], $minBalance, $amount, $minBalance]);
    clearSelectCache('user');
    return $stmt->rowCount() === 1;
}
function addBalance($userId, $amount)
{
    global $pdo;
    if ($amount <= 0) {
        return;
    }
    $stmt = $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?");
    $stmt->execute([$amount, $userId]);
    clearSelectCache('user');
}
function consumeDiscountCode($code, $userId): bool
{
    global $pdo;
    $pdo->beginTransaction();
    try {
        $rows=promoSql($pdo,'SELECT * FROM discountsell WHERE codeDiscount=?'.promoLock($pdo),[$code])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) return false;
        $row=$rows[0];
        $uses=promoSql($pdo,'SELECT COUNT(*) FROM giftcodeconsumed WHERE id_user=? AND code=?',[$userId,$code])->fetchColumn();
        if ($uses>=(int)$row['useuser'] || (int)$row['usedDiscount']>=(int)$row['limitDiscount']
            || ((int)$row['time'] && time()>=(int)$row['time'])) return false;
        promoSql($pdo,'UPDATE discountsell SET usedDiscount=usedDiscount+1 WHERE id=?',[$row['id']]);
        promoSql($pdo,'INSERT INTO giftcodeconsumed (id_user,code) VALUES (?,?)',[$userId,$code]);
        $pdo->commit();
        clearSelectCache('discountsell');
        return true;
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
function releaseDiscountCode($code, $userId): void
{
    global $pdo;
    $pdo->prepare("UPDATE discountsell SET usedDiscount = CAST(usedDiscount AS UNSIGNED) - 1 WHERE codeDiscount = ? AND CAST(usedDiscount AS UNSIGNED) > 0")->execute([$code]);
    $pdo->prepare("DELETE FROM giftcodeconsumed WHERE id_user = ? AND code = ? LIMIT 1")->execute([$userId, $code]);
    clearSelectCache('discountsell');
}
function admin_order_price(array $owner, array $product): int
{
    $price = floatval($product['price_product']);
    if (intval($owner['pricediscount'] ?? 0) != 0) {
        $price = $price - ($price * $owner['pricediscount']) / 100;
    }
    return (int) max(0, round($price));
}
function cancelPendingGatewayOrders($id_user): void
{
    global $pdo;
    $pendingInvoice = "id_user = ? AND Status = 'unpaid' AND NOT EXISTS (SELECT 1 FROM payment_report pr WHERE pr.id_order = invoice.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting', 'paid'))";
    $pendingService = "id_user = ? AND status = 'unpaid' AND NOT EXISTS (SELECT 1 FROM payment_report pr WHERE pr.id_order = service_other.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting', 'paid'))";
    if (promoRules($pdo)) {
        foreach (promoSql($pdo,"SELECT id_invoice FROM invoice WHERE $pendingInvoice",[$id_user])->fetchAll(PDO::FETCH_COLUMN) as $id) {
            promoFinish($pdo,'buy:'.$id,false);
        }
    }
    $stmt = $pdo->prepare("SELECT discount_code FROM invoice WHERE $pendingInvoice AND discount_code IS NOT NULL AND discount_code != ''");
    $stmt->execute([$id_user]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
        releaseDiscountCode($code, $id_user);
    }
    $stmt = $pdo->prepare("SELECT value FROM service_other WHERE $pendingService");
    $stmt->execute([$id_user]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $details = json_decode((string)$value,true);
        if (isset($details['id_order'])) promoFinish($pdo,'renew:'.$details['id_order'],false);
        $code = json_decode((string) $value, true)['discount_code'] ?? '';
        if ($code !== '') {
            releaseDiscountCode($code, $id_user);
        }
    }
    $stmt = $pdo->prepare("DELETE FROM invoice WHERE $pendingInvoice");
    $stmt->execute([$id_user]);
    $stmt = $pdo->prepare("DELETE FROM service_other WHERE $pendingService");
    $stmt->execute([$id_user]);
    clearSelectCache('invoice');
    clearSelectCache('service_other');
}
function linkPaymentToOrder(string $order_id, $user, ?string $checkoutUrl = null): bool
{
    global $pdo;
    $type = 'topup';
    $targetId = null;
    $invoiceId = null;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT id FROM payment_report WHERE id_order = ? AND id_user = ? AND payment_Status = 'Unpaid' FOR UPDATE");
        $stmt->execute([$order_id, $user['id']]);
        $paymentId = $stmt->fetchColumn();
        if (!$paymentId) {
            return false;
        }
        if (in_array($user['step'], ['get_step_payment_buy', 'get_step_payment_service'], true)) {
            $purchase = $user['step'] === 'get_step_payment_buy';
            $table = $purchase ? 'invoice' : 'service_other';
            $key = $purchase ? 'id_invoice' : 'id';
            $stmt = $pdo->prepare("SELECT * FROM $table WHERE $key = ? AND id_user = ? AND Status = 'unpaid' FOR UPDATE");
            $stmt->execute([$user['Processing_value_one'], $user['id']]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$order) {
                return false;
            }
            if (!empty($order['id_payment'])) {
                $prior = $pdo->prepare("SELECT payment_Status FROM payment_report WHERE id_order = ? FOR UPDATE");
                $prior->execute([$order['id_payment']]);
                if (in_array($prior->fetchColumn(), ['paid', 'waiting', 'Unpaid'], true)) {
                    return false;
                }
            }
            $type = $purchase ? 'buy' : $order['type'];
            $targetId = $order[$key];
            $invoiceId = $purchase ? $targetId : (json_decode($order['value'], true)['id_invoice'] ?? null);
            $pdo->prepare("UPDATE $table SET id_payment = ? WHERE $key = ?")->execute([$order_id, $targetId]);
        }
        $pdo->prepare("UPDATE payment_report SET order_type = ?, delivery_target_id = ?, delivery_invoice_id = ?, checkout_url = ? WHERE id = ?")
            ->execute([$type, $targetId, $invoiceId, $checkoutUrl, $paymentId]);
        $pdo->commit();
        clearSelectCache('payment_report');
        clearSelectCache('invoice');
        clearSelectCache('service_other');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    if ($targetId !== null) {
        step('home', $user['id']);
    }
    return true;
}

function paymentOrder($order_id): array
{
    return [
        'invoice' => select("invoice", "*", "id_payment", $order_id, "select") ?: false,
        'service' => select("service_other", "*", "id_payment", $order_id, "select") ?: false,
    ];
}
function claimPaymentPaid($order_id)
{
    global $pdo;
    $stmt = $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid', fulfillment_status = 'queued', receipt_origin = 'gateway', delivery_updated_at = UNIX_TIMESTAMP() WHERE id_order = :id_order AND payment_Status <> 'paid' AND COALESCE(Payment_Method, '') NOT IN ('DigiPay credit','cart to cart','arze digital offline')");
    $stmt->bindValue(':id_order', $order_id);
    $stmt->execute();
    clearSelectCache('payment_report');
    return $stmt->rowCount() >= 1;
}
