<?php

function paymentDeliveryLock(PDO $pdo, int $paymentId): bool
{
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $stmt->execute(['mirza_delivery_' . $paymentId]);
    return (int) $stmt->fetchColumn() === 1;
}

function releasePaymentDeliveryLock(PDO $pdo, int $paymentId): void
{
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $stmt->execute(['mirza_delivery_' . $paymentId]);
}

function paymentDeliveryNote(PDO $pdo, int $id, string $from, string $to, string $reason): void
{
    $pdo->prepare("UPDATE payment_report SET fulfillment_status = ?, delivery_reason = ?, delivery_updated_at = ?
        WHERE id = ? AND payment_Status = 'paid' AND fulfillment_status = ?")
        ->execute([$to, $reason, time(), $id, $from]);
    clearSelectCache('payment_report');
}

function paymentDeliveryLink(PDO $pdo, array $payment): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_payment = ? AND id_user = ? LIMIT 2 FOR UPDATE");
    $stmt->execute([$payment['id_order'], $payment['id_user']]);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT * FROM service_other WHERE id_payment = ? AND id_user = ? LIMIT 2 FOR UPDATE");
    $stmt->execute([$payment['id_order'], $payment['id_user']]);
    $changes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $declared = $payment['order_type'];
    if (count($invoices) + count($changes) > 1) {
        return null;
    }
    if ($invoices === [] && $changes === []) {
        $legacy = (string) $payment['id_invoice'];
        $legacyStep = json_decode($legacy, true)['step'] ?? explode('|', $legacy, 2)[0];
        return ($declared === 'topup' || ($declared === null && $legacyStep === 'get_step_payment'))
            && $payment['delivery_target_id'] === null ? ['type' => 'topup'] : null;
    }

    $change = $changes[0] ?? null;
    $invoice = $invoices[0] ?? null;
    $type = $change['type'] ?? 'buy';
    $targetId = (string) ($change['id'] ?? $invoice['id_invoice']);
    if (($declared !== null && $declared !== $type && !($declared === 'service' && $change !== null))
        || ($payment['delivery_target_id'] !== null && (string) $payment['delivery_target_id'] !== $targetId)
        || !in_array($type, ['buy', 'extend_user', 'extra_user', 'extra_time_user'], true)) {
        return null;
    }
    $params = $change !== null ? json_decode($change['value'], true) : [];
    if ($change !== null) {
        if (!is_array($params)) {
            return null;
        }
        $invoiceId = $payment['delivery_invoice_id'] ?? $params['id_invoice'] ?? null;
        $sql = 'SELECT * FROM invoice WHERE id_user = ? AND username = ?';
        $bindings = [$payment['id_user'], $change['username']];
        if ($invoiceId !== null) {
            $sql .= ' AND id_invoice = ?';
            $bindings[] = $invoiceId;
        }
        $stmt = $pdo->prepare($sql . ' LIMIT 2 FOR UPDATE');
        $stmt->execute($bindings);
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($matches) !== 1) {
            return null;
        }
        $invoice = $matches[0];
        if ($invoice['Status'] === 'fulfilling' || in_array($invoice['Status'], ['unpaid', 'Unsuccessful'], true)) {
            return null;
        }
    }
    return [
        'type' => $type, 'invoice' => $invoice, 'change' => $change, 'params' => $params,
        'target_id' => $targetId, 'order_price' => (int) ($change['price'] ?? $invoice['price_product']),
    ];
}

function paymentDeliveryWrite(PDO $pdo, array $payment, string $status, ?string $reason = null): void
{
    $pdo->prepare("UPDATE payment_report SET fulfillment_status = ?, delivery_reason = ?, delivery_updated_at = ? WHERE id = ?")
        ->execute([$status, $reason, time(), $payment['id']]);
    clearSelectCache('payment_report');
}

function paymentDeliveryCashback(array $payment, array $texts): float
{
    $method = $payment['Payment_Method'];
    $key = match ($method) {
        'cart to cart' => 'chashbackcart',
        'arze digital offline' => $payment['dec_not_confirmed'] === $texts['common']['labels']['autoConfirmedByBot'] ? 'chashbackcart' : null,
        'Star Telegram' => 'chashbackstar',
        'aqayepardakht' => 'chashbackaqaypardokht',
        'Currency Rial 1' => 'chashbackiranpay1',
        'Currency Rial 2' => 'chashbackiranpay2',
        'AbanGateway' => 'chashbackiranpay4',
        'nowpayment' => 'cashbacknowpayment',
        'plisio' => 'chashbackplisio',
        'variza' => 'chashbackvariza',
        'zarinpal' => 'chashbackzarinpal',
        default => null,
    };
    $percent = $key === null ? 0 : (float) config_get('pay', $key);
    $amount = max(0, (int) $payment['price'] * $percent / 100);
    return in_array($method, ['AbanGateway', 'variza'], true) ? (float) (int) $amount : $amount;
}

function notifyPaymentDeliveryCashback(array $payment, float $amount, array $texts): void
{
    if ($amount <= 0) {
        return;
    }
    try {
        sendmessage($payment['id_user'], sprintf($texts['paymentGateway']['giftReport'], $amount), null, 'HTML');
    } catch (Throwable $error) {
        error_log('Cashback notification failed for payment record ' . $payment['id']);
    }
}

function preparePaymentDelivery(PDO $pdo, int $paymentId, array $texts): ?array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM payment_report WHERE id = ? AND payment_Status = 'paid' AND fulfillment_status = 'queued' AND COALESCE(receipt_review,'') <> 'fraud' FOR UPDATE");
        $stmt->execute([$paymentId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT * FROM user WHERE id = ? FOR UPDATE');
        $stmt->execute([$payment['id_user']]);
        $buyer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$buyer || !is_numeric($payment['price']) || (int) $payment['price'] <= 0) {
            paymentDeliveryWrite($pdo, $payment, 'review', 'payment_details');
            $pdo->commit();
            return null;
        }
        $link = paymentDeliveryLink($pdo, $payment);
        $expected = $link['change']['status'] ?? $link['invoice']['Status'] ?? null;
        if ($link === null || ($link['type'] !== 'topup' && $expected !== 'unpaid')) {
            $pdo->prepare("UPDATE payment_report SET delivery_wallet_delta = 0 WHERE id = ?")->execute([$paymentId]);
            paymentDeliveryWrite($pdo, $payment, 'review', 'missing_order');
            $pdo->commit();
            return null;
        }
        $link += ['target_id' => null, 'invoice' => null, 'change' => null, 'params' => [], 'order_price' => 0];

        $panel = null;
        $product = null;
        if ($link['type'] !== 'topup') {
            $invoice = $link['invoice'];
            $params = $link['params'];
            $panel = select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
            if (!$panel) {
                paymentDeliveryWrite($pdo, $payment, 'queued', 'panel_unavailable');
                $pdo->commit();
                return null;
            }
            if ($link['type'] === 'buy') {
                $custom = $texts['users']['customSellVolume'];
                if (in_array($invoice['name_product'], [$custom['btnVolume'], $custom['btnService']], true)) {
                    $product = ['code_product' => 'customvolume'];
                } else {
                    $stmt = $pdo->prepare("SELECT * FROM product WHERE name_product = ? AND (Location = ? OR Location = '/all')");
                    $stmt->execute([$invoice['name_product'], $invoice['Service_location']]);
                    $product = $stmt->fetch(PDO::FETCH_ASSOC);
                }
            } elseif ($link['type'] === 'extend_user') {
                if (($params['code_product'] ?? null) === 'custom_volume') {
                    $product = [
                        'code_product' => 'custom_volume', 'name_product' => $invoice['name_product'],
                        'price_product' => $link['order_price'], 'Service_time' => $params['Service_time'] ?? null,
                        'Volume_constraint' => $params['volumebuy'] ?? null,
                    ];
                } else {
                    $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = ? OR Location = '/all') AND agent = ? AND code_product = ?");
                    $stmt->execute([$invoice['Service_location'], $buyer['agent'], $params['code_product'] ?? null]);
                    $product = $stmt->fetch(PDO::FETCH_ASSOC);
                }
            }
            if (($link['type'] === 'buy' && empty($product['code_product']))
                || ($link['type'] === 'extend_user' && (!isset($product['Service_time'], $product['Volume_constraint']) || empty($product['code_product'])))
                || ($link['type'] === 'extra_user' && !is_numeric($params['volume_value'] ?? null))
                || ($link['type'] === 'extra_time_user' && !is_numeric($params['day'] ?? null))) {
                paymentDeliveryWrite($pdo, $payment, 'queued', 'order_details');
                $pdo->commit();
                return null;
            }
        }

        $paidAmount = (int) $payment['price'];
        $delta = min(0, $paidAmount - $link['order_price']);
        $insufficient = $delta < 0 && !deductBalance($buyer, -$delta);
        $beforeCredit = cardCreditSnapshot($pdo, $payment);
        if ($insufficient) {
            addBalance($buyer['id'], $paidAmount);
            if (in_array($link['type'],['buy','extend_user'],true)) {
                $ref=$link['type']==='buy' ? 'buy:'.$link['invoice']['id_invoice'] : 'renew:'.($link['params']['id_order']??'');
                promoFinish($pdo,$ref,false);
            }
            $discount = $link['change'] === null ? ($link['invoice']['discount_code'] ?? null) : ($link['params']['discount_code'] ?? null);
            if ($discount !== null && $discount !== '') {
                releaseDiscountCode($discount, $buyer['id']);
            }
        } elseif ($link['type'] === 'topup') {
            addBalance($buyer['id'], $paidAmount);
        }
        if ($link['type'] === 'buy') {
            $pdo->prepare('UPDATE invoice SET Status = ?, discount_code = CASE WHEN ? THEN NULL ELSE discount_code END WHERE id_invoice = ?')
                ->execute([$insufficient ? 'Unsuccessful' : 'fulfilling', (int) $insufficient, $link['invoice']['id_invoice']]);
        } elseif ($link['change'] !== null) {
            $pdo->prepare('UPDATE service_other SET status = ? WHERE id = ?')
                ->execute([$insufficient ? 'failed' : 'fulfilling', $link['change']['id']]);
        }
        $status = $insufficient ? 'wallet_refunded' : ($link['type'] === 'topup' ? 'fulfilled' : 'processing');
        $cashback = $status !== 'processing' ? paymentDeliveryCashback($payment, $texts) : 0;
        addBalance($payment['id_user'], $cashback);
        $pdo->prepare('UPDATE payment_report SET order_type = ?, delivery_target_id = ?, delivery_invoice_id = ?, delivery_wallet_delta = ?, delivery_order_amount = ? WHERE id = ?')
            ->execute([$link['type'], $link['target_id'], $link['invoice']['id_invoice'] ?? null, $insufficient ? null : $delta, $link['order_price'], $paymentId]);
        cardRecordCredit($pdo, $payment, $beforeCredit);
        paymentDeliveryWrite($pdo, $payment, $status);
        $pdo->commit();
        clearSelectCache('invoice');
        clearSelectCache('service_other');
        notifyPaymentDeliveryCashback($payment, $cashback, $texts);
        return $link + ['payment' => $payment, 'buyer' => $buyer, 'panel' => $panel, 'product' => $product, 'status' => $status];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

// The caller holds the delivery lock. Keep the wallet, service state, and queue transition atomic.
function settlePaymentDelivery(PDO $pdo, array $payment, string $outcome, $panelOutput = null, ?array $trialUpgrade = null): bool
{
    global $textbotlang;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM payment_report WHERE id = ? AND payment_Status = 'paid' FOR UPDATE");
        $stmt->execute([$payment['id']]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current || !in_array($current['fulfillment_status'], ['processing', 'review'], true)
            || $current['delivery_wallet_delta'] === null
            || ($outcome === 'fulfilled' && $current['delivery_order_amount'] === null)) {
            $pdo->rollBack();
            return false;
        }
        $link = paymentDeliveryLink($pdo, $current);
        $targetStatus = $link['change']['status'] ?? $link['invoice']['Status'] ?? null;
        if ($targetStatus !== 'fulfilling' && ($outcome !== 'wallet_refunded' || $current['delivery_reason'] !== 'missing_order')) {
            $pdo->rollBack();
            return false;
        }
        if ($current['receipt_review'] === 'fraud') return false;
        $beforeCredit = cardCreditSnapshot($pdo, $current);
        $adjustment = match ($outcome) {
            'queued' => -(int) $current['delivery_wallet_delta'],
            'wallet_refunded' => (int) $current['price'] - (int) $current['delivery_wallet_delta'],
            'fulfilled' => max(0, (int) $current['price'] - (int) $current['delivery_order_amount']),
            default => 0,
        };
        if ($adjustment !== 0) {
            $stmt = $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?");
            $stmt->execute([$adjustment, $current['id_user']]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Delivery wallet owner is missing');
            }
            clearSelectCache('user');
        }
        if ($targetStatus === 'fulfilling') {
            if ($link['type'] === 'buy') {
                $status = match ($outcome) {
                    'fulfilled' => 'active',
                    'queued' => 'unpaid',
                    default => 'Unsuccessful',
                };
                $pdo->prepare("UPDATE invoice SET Status = ? WHERE id_invoice = ?")
                    ->execute([$status, $link['invoice']['id_invoice']]);
                if ($outcome === 'fulfilled' && is_string($panelOutput)) {
                    $pdo->prepare("UPDATE invoice SET user_info = ? WHERE id_invoice = ?")
                        ->execute([$panelOutput, $link['invoice']['id_invoice']]);
                }
            } else {
                $status = match ($outcome) {
                    'fulfilled' => 'paid',
                    'queued' => 'unpaid',
                    default => 'failed',
                };
                $pdo->prepare("UPDATE service_other SET status = ?, output = COALESCE(?, output) WHERE id = ?")
                    ->execute([$status, is_array($panelOutput) ? json_encode($panelOutput, JSON_THROW_ON_ERROR) : null, $link['change']['id']]);
                if ($outcome === 'fulfilled') {
                    $invoice = $link['invoice'];
                    $panel = select('marzban_panel', 'type', 'name_panel', $invoice['Service_location'], 'select');
                    $notifications = json_decode((string) $invoice['notifctions'], true) ?? [];
                    $notifications = [
                        'volume' => $link['type'] === 'extra_time_user' && !empty($notifications['volume']),
                        'time' => $link['type'] === 'extra_user' && !empty($notifications['time']),
                    ];
                    $pdo->prepare("UPDATE invoice SET Status = CASE WHEN Status = 'archivedbyuser' THEN Status ELSE 'active' END,
                        notifctions = ?, uuid = NULL, user_info = CASE WHEN ? THEN user_info ELSE NULL END WHERE id_invoice = ?")
                        ->execute([json_encode($notifications), (int) (($panel['type'] ?? null) === 'WGDashboard'), $invoice['id_invoice']]);
                    if ($trialUpgrade !== null) {
                        $pdo->prepare('UPDATE invoice SET name_product = ?, price_product = ? WHERE id_invoice = ? AND name_product = ?')
                            ->execute([$trialUpgrade['name'], $trialUpgrade['price'], $link['invoice']['id_invoice'], $trialUpgrade['trial']]);
                    }
                }
            }
        }
        if ($outcome === 'wallet_refunded' && $targetStatus === 'fulfilling') {
            $discount = $link['type'] === 'buy' ? ($link['invoice']['discount_code'] ?? null) : ($link['params']['discount_code'] ?? null);
            if ($discount !== null && $discount !== '') {
                releaseDiscountCode($discount, $current['id_user']);
                if ($link['type'] === 'buy') {
                    $pdo->prepare('UPDATE invoice SET discount_code = NULL WHERE id_invoice = ?')
                        ->execute([$link['invoice']['id_invoice']]);
                }
            }
        }
        if (in_array($outcome,['fulfilled','wallet_refunded'],true) && in_array($link['type']??'',['buy','extend_user'],true)) {
            $ref = $link['type']==='buy' ? 'buy:'.$link['invoice']['id_invoice'] : 'renew:'.($link['params']['id_order']??'');
            promoFinish($pdo,$ref,$outcome==='fulfilled');
        }
        if ($outcome === 'queued') {
            $pdo->prepare('UPDATE payment_report SET delivery_wallet_delta = NULL WHERE id = ?')->execute([$current['id']]);
        }
        $cashback = $outcome === 'fulfilled' ? paymentDeliveryCashback($current, $textbotlang) : 0;
        addBalance($current['id_user'], $cashback);
        if ($outcome !== 'queued') cardRecordCredit($pdo, $current, $beforeCredit);
        paymentDeliveryWrite($pdo, $current, $outcome, $outcome === 'queued' ? 'panel_unavailable' : null);
        $pdo->commit();
        clearSelectCache('invoice');
        clearSelectCache('service_other');
        notifyPaymentDeliveryCashback($current, $cashback, $textbotlang);
        return true;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function creditManualPaymentOnce(PDO $pdo, array $payment, int $amount, string $audit): bool
{
    if ($amount <= 0) {
        return false;
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid', fulfillment_status = 'wallet_credited',
            delivery_updated_at = ?, price = ?, dec_not_confirmed = CONCAT_WS(?, NULLIF(dec_not_confirmed, ''), ?)
            WHERE id = ? AND payment_Status = 'waiting' AND COALESCE(Payment_Method, '') <> 'DigiPay credit'");
        $stmt->execute([time(), $amount, "\n", $audit, $payment['id']]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        $stmt = $pdo->prepare('UPDATE user SET Balance = Balance + ? WHERE id = ?');
        $stmt->execute([$amount, $payment['id_user']]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        $pdo->commit();
        clearSelectCache('user');
        clearSelectCache('payment_report');
        return true;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
