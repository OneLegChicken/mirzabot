<?php

require_once __DIR__ . '/customer_orders.php';

const ADMIN_DELIVERY_FILTER = "payment_Status = 'paid' AND COALESCE(bottype, '') = ''
    AND fulfillment_status IN ('queued', 'pending', 'processing', 'review')";
const ADMIN_DELIVERY_PAGE_SIZE = 6;

function adminDeliveryPayment(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM payment_report WHERE id = ? AND ' . ADMIN_DELIVERY_FILTER);
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function adminDeliveryView(PDO $pdo, int $page, array $messages): array
{
    $labels = $messages['Admin']['deliveryQueue'];
    $total = (int) $pdo->query('SELECT COUNT(*) FROM payment_report WHERE ' . ADMIN_DELIVERY_FILTER)->fetchColumn();
    $lastPage = max(1, (int) ceil($total / ADMIN_DELIVERY_PAGE_SIZE));
    $page = max(1, min($page, $lastPage));
    $stmt = $pdo->prepare('SELECT id, id_order, fulfillment_status FROM payment_report WHERE ' . ADMIN_DELIVERY_FILTER
        . ' ORDER BY id LIMIT :size OFFSET :offset');
    $stmt->bindValue(':size', ADMIN_DELIVERY_PAGE_SIZE, PDO::PARAM_INT);
    $stmt->bindValue(':offset', ($page - 1) * ADMIN_DELIVERY_PAGE_SIZE, PDO::PARAM_INT);
    $stmt->execute();
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $payment) {
        $rows[] = [['text' => $payment['id_order'] . ' · ' . $labels[$payment['fulfillment_status']],
            'callback_data' => 'deliveryopen:' . $payment['id']]];
    }
    $pages = [];
    if ($page > 1) {
        $pages[] = ['text' => $messages['users']['page']['previous'], 'callback_data' => 'deliveryqueue:' . ($page - 1)];
    }
    if ($page < $lastPage) {
        $pages[] = ['text' => $messages['users']['page']['next'], 'callback_data' => 'deliveryqueue:' . ($page + 1)];
    }
    if ($pages !== []) {
        $rows[] = $pages;
    }
    $rows[] = [['text' => $messages['Admin']['backAdminBtn'], 'callback_data' => 'admin']];
    $text = sprintf($labels['title'], number_format($total));
    if ($total === 0) {
        $text .= "\n\n" . $labels['empty'];
    }
    return [$text, json_encode(['inline_keyboard' => $rows])];
}

function adminDeliveryCanResolve(array $payment, string $action): bool
{
    return in_array($payment['fulfillment_status'], ['processing', 'review'], true)
        && $payment['delivery_wallet_delta'] !== null
        && ($action === 'refund' || $payment['delivery_reason'] !== 'missing_order');
}

function retryAdminDelivery(PDO $pdo, int $id): bool
{
    $payment = adminDeliveryPayment($pdo, $id);
    return $payment !== null && $payment['fulfillment_status'] === 'queued'
        && DirectPayment($payment['id_order'], retry: true);
}

function adminDeliveryDetail(PDO $pdo, int $id, array $messages, string $notice = ''): array
{
    $labels = $messages['Admin']['deliveryQueue'];
    $orderLabels = $messages['users']['orderTracking'];
    $payment = adminDeliveryPayment($pdo, $id);
    $rows = [];
    $text = $labels['unavailable'];
    if ($payment !== null) {
        $code = htmlspecialchars((string) $payment['id_order'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $customer = htmlspecialchars((string) $payment['id_user'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $gateway = htmlspecialchars((string) $payment['Payment_Method'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $text = sprintf($orderLabels['tracking'], $code) . "\n" . sprintf($labels['customer'], $customer)
            . "\n" . $gateway . ' · ' . sprintf($orderLabels['amount'],
                number_format(recordedPaymentAmount($payment['price'], $payment['fee_amount'], $payment['gross_amount'])))
            . "\n" . ($orderLabels[$payment['order_type']] ?? $orderLabels['payment'])
            . "\n" . $labels[$payment['fulfillment_status']];
        if (!empty($payment['delivery_invoice_id'])) {
            $text .= "\n" . sprintf($labels['target'], htmlspecialchars($payment['delivery_invoice_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $stmt = $pdo->prepare('SELECT username, Service_location FROM invoice WHERE id_invoice = ? AND id_user = ?');
            $stmt->execute([$payment['delivery_invoice_id'], $payment['id_user']]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($invoice) {
                $service = htmlspecialchars($invoice['username'] . ' · ' . $invoice['Service_location'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $text .= "\n" . sprintf($orderLabels['serviceName'], $service);
            }
        }
        if (isset($labels[$payment['delivery_reason'] ?? ''])) {
            $text .= "\n" . $labels[$payment['delivery_reason']];
        }
        if ($payment['fulfillment_status'] === 'queued') {
            $rows[] = [['text' => $labels['retry'], 'callback_data' => 'deliveryretry:' . $id, 'style' => 'primary']];
        } elseif (adminDeliveryCanResolve($payment, 'refund')) {
            if (adminDeliveryCanResolve($payment, 'delivered')) {
                $rows[] = [['text' => $labels['markDelivered'], 'callback_data' => 'deliveryconfirm:delivered:' . $id]];
            }
            $rows[] = [['text' => $labels['refundWallet'], 'callback_data' => 'deliveryconfirm:refund:' . $id, 'style' => 'danger']];
        } else {
            $text .= "\n\n" . $labels['legacyNotice'];
        }
    }
    $rows[] = [['text' => $labels['back'], 'callback_data' => 'deliveryqueue:1']];
    return [$notice === '' ? $text : "$notice\n\n$text", json_encode(['inline_keyboard' => $rows])];
}

function adminDeliveryConfirm(PDO $pdo, int $id, string $action, array $messages): array
{
    $labels = $messages['Admin']['deliveryQueue'];
    if (!paymentDeliveryLock($pdo, $id)) {
        return adminDeliveryDetail($pdo, $id, $messages, $labels['unchanged']);
    }
    try {
        $payment = adminDeliveryPayment($pdo, $id);
    } finally {
        releasePaymentDeliveryLock($pdo, $id);
    }
    if ($payment === null || !adminDeliveryCanResolve($payment, $action)) {
        return adminDeliveryDetail($pdo, $id, $messages);
    }
    $code = htmlspecialchars((string) $payment['id_order'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = sprintf($messages['users']['orderTracking']['tracking'], $code) . "\n\n";
    $text .= $action === 'refund'
        ? sprintf($labels['confirmRefund'], number_format((int) $payment['price'] - (int) $payment['delivery_wallet_delta']))
        : $labels['confirmDelivered'];
    return [$text, json_encode(['inline_keyboard' => [
        [['text' => $labels['confirm'], 'callback_data' => "deliveryresolve:$action:$id", 'style' => $action === 'refund' ? 'danger' : 'success']],
        [['text' => $labels['back'], 'callback_data' => 'deliveryopen:' . $id]],
    ]])];
}

function resolveAdminDelivery(PDO $pdo, int $id, string $action, array $messages): bool
{
    if (!paymentDeliveryLock($pdo, $id)) {
        return false;
    }
    try {
        $payment = adminDeliveryPayment($pdo, $id);
        if ($payment === null || !adminDeliveryCanResolve($payment, $action)
            || !settlePaymentDelivery($pdo, $payment, $action === 'refund' ? 'wallet_refunded' : 'fulfilled')) {
            return false;
        }
        $label = $messages['Admin']['deliveryQueue'][$action === 'refund' ? 'customerRefund' : 'customerDelivered'];
        $code = htmlspecialchars((string) $payment['id_order'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        sendmessage($payment['id_user'], sprintf($label, $code),
            customerOrderReceiptKeyboard($messages['users']['orderTracking'], $id), 'HTML');
        return true;
    } finally {
        releasePaymentDeliveryLock($pdo, $id);
    }
}
