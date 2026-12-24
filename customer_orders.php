<?php

require_once __DIR__ . '/payment_checkout.php';

function customerOrderRows(PDO $pdo, string $owner, string $testName, int $page, ?int $paymentId = null): array
{
    // Gateway and service timestamps are stored in Tehran local time; invoice timestamps are Unix seconds.
    $paymentSource = "SELECT 'payment' AS source, CAST(id AS CHAR) AS reference,
            TIMESTAMPDIFF(SECOND, '1970-01-01 03:30:00', time) AS created
        FROM payment_report
        WHERE id_user = :payment_owner AND COALESCE(bottype, '') = ''
          AND COALESCE(Payment_Method, '') NOT IN ('', 'add balance by admin', 'low balance by admin')";
    $params = ['payment_owner' => $owner, 'display_owner' => $owner];
    if ($paymentId !== null) {
        $references = $paymentSource . ' AND id = :payment_id';
        $params['payment_id'] = $paymentId;
    } else {
        $references = "$paymentSource
            UNION ALL
            SELECT 'invoice', purchase.id_invoice, CAST(purchase.time_sell AS SIGNED)
            FROM (
                SELECT id_invoice FROM invoice WHERE id_user = :invoice_owner
                UNION
                SELECT transferred.id_invoice FROM service_other transfer
                JOIN invoice transferred ON transferred.username = transfer.username
                WHERE transfer.id_user = :former_owner AND transfer.type = 'transfertouser'
            ) AS candidates
            JOIN invoice purchase ON purchase.id_invoice = candidates.id_invoice
            WHERE COALESCE((
                  SELECT transfer.id_user FROM service_other transfer
                  WHERE transfer.username = purchase.username AND transfer.type = 'transfertouser'
                  ORDER BY transfer.id LIMIT 1
              ), purchase.id_user) = :invoice_payer
              AND COALESCE(purchase.id_payment, '') IN ('', 'none')
              AND purchase.name_product NOT IN (:test_name, 'usertest') AND purchase.price_product > 0
              AND LOWER(purchase.Status) NOT IN ('unpaid', 'unsuccessful')
            UNION ALL
            SELECT 'service', CAST(id AS CHAR), TIMESTAMPDIFF(SECOND, '1970-01-01 03:30:00', time)
            FROM service_other
            WHERE id_user = :service_owner AND COALESCE(id_payment, '') IN ('', 'none')
              AND type IN ('extend_user', 'extra_user', 'extra_time_user')
              AND (status = 'paid' OR (type <> 'extend_user' AND status = '' AND output <> ''))";
        $params += [
            'invoice_owner' => $owner, 'former_owner' => $owner, 'invoice_payer' => $owner,
            'service_owner' => $owner, 'test_name' => $testName,
        ];
    }

    $statement = $pdo->prepare("SELECT refs.source, refs.created, p.id AS payment_id, p.id_order, p.Payment_Method, p.payment_Status,
            p.checkout_url, p.message_id,
            p.price AS payment_price, p.gross_amount, p.fee_amount, p.order_type, p.fulfillment_status,
            p.id_invoice AS legacy_context, i.id_invoice, i.price_product, i.Status AS invoice_status,
            CASE WHEN i.id_user = viewer.owner THEN i.id_invoice ELSE owned_service.id_invoice END AS view_invoice_id,
            CASE WHEN i.id_user = viewer.owner THEN i.Status ELSE owned_service.Status END AS view_invoice_status,
            s.id AS service_id, s.type AS service_type, s.status AS service_status, s.price AS service_price,
            s.payable_amount, COALESCE(CASE WHEN i.id_user = viewer.owner THEN i.username END, s.username) AS service_name
        FROM (SELECT * FROM ($references) AS orders
              ORDER BY created DESC, source, reference DESC LIMIT :size OFFSET :offset) AS refs
        CROSS JOIN (SELECT :display_owner AS owner) AS viewer
        LEFT JOIN payment_report p ON refs.source = 'payment' AND p.id = refs.reference
        LEFT JOIN invoice i ON i.id_invoice = CASE WHEN refs.source = 'invoice' THEN refs.reference ELSE (
            SELECT related.id_invoice FROM invoice related
            WHERE related.id_payment = p.id_order AND related.id_user = p.id_user
            ORDER BY related.time_sell DESC, related.id_invoice DESC LIMIT 1
        ) END
        LEFT JOIN service_other s ON s.id = CASE WHEN refs.source = 'service' THEN refs.reference ELSE (
            SELECT related.id FROM service_other related
            WHERE related.id_payment = p.id_order AND related.id_user = p.id_user
            ORDER BY related.id DESC LIMIT 1
        ) END
        LEFT JOIN invoice owned_service ON owned_service.id_user = viewer.owner AND owned_service.username = s.username
          AND owned_service.id_invoice = COALESCE(p.delivery_invoice_id,
            JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(s.value), s.value, '{}'), '$.id_invoice')),
            (SELECT CASE WHEN COUNT(*) = 1 THEN MAX(candidate.id_invoice) END FROM invoice candidate
             WHERE candidate.id_user = s.id_user AND candidate.username = s.username))
        ORDER BY refs.created DESC, refs.source, refs.reference DESC");
    foreach ($params as $name => $value) {
        $statement->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $statement->bindValue(':size', $paymentId === null ? 6 : 1, PDO::PARAM_INT);
    $statement->bindValue(':offset', $paymentId === null ? ($page - 1) * 5 : 0, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function trackedPaymentType(array $order): string
{
    if (!empty($order['order_type'])) {
        return $order['order_type'];
    }
    if ($order['id_invoice'] !== null) {
        return 'buy';
    }
    if ($order['service_type'] !== null) {
        return $order['service_type'];
    }
    $context = (string) $order['legacy_context'];
    $legacyStep = json_decode($context, true)['step'] ?? explode('|', $context, 2)[0];
    return match ($legacyStep) {
        'get_step_payment_buy', 'getconfigafterpay' => 'buy',
        'getextenduser' => 'extend_user',
        'getextravolumeuser' => 'extra_user',
        'getextratimeuser' => 'extra_time_user',
        'get_step_payment_service' => 'service',
        'get_step_payment' => 'topup',
        default => 'payment',
    };
}

function recordedPaymentAmount($base, $fee, $gross): float
{
    return (float) $gross > 0 ? (float) $gross : (float) $base + (float) $fee;
}

function customerOrderDelivery(array $order, string $type): ?string
{
    if ($order['source'] !== 'payment') {
        return $type . 'Ready';
    }
    if (strtolower((string) $order['payment_Status']) !== 'paid') {
        return null;
    }
    return match ($order['fulfillment_status']) {
        'fulfilled' => $type . 'Ready',
        'wallet_refunded' => 'walletRefunded',
        'wallet_credited' => 'walletCredited',
        'pending', 'queued', 'processing' => 'fulfillmentPending',
        'review' => 'fulfillmentReview',
        default => match (true) {
            $order['service_status'] === 'paid' => $type . 'Ready',
            $order['service_status'] === 'failed' => 'fulfillmentFailed',
            in_array($order['invoice_status'], [
                'active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'archivedbyuser', 'disablebyadmin',
            ], true) => 'buyReady',
            default => null,
        },
    };
}

function customerOrderText(array $order, array $labels): string
{
    $esc = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $recordedAmount = false;
    if ($order['source'] === 'payment') {
        $type = trackedPaymentType($order);
        $code = $order['id_order'];
        $amount = recordedPaymentAmount($order['payment_price'], $order['fee_amount'], $order['gross_amount']);
        $method = match ($order['Payment_Method']) {
            'DigiPay credit' => $labels['digipay'],
            'cart to cart' => $labels['card'],
            default => $order['Payment_Method'],
        };
        $state = match (strtolower((string) $order['payment_Status'])) {
            'unpaid' => 'awaiting',
            'waiting' => 'receiptReview',
            'paid' => 'approved',
            'expire' => 'expired',
            'reject' => 'rejected',
            default => 'unknown',
        };
    } else {
        $purchase = $order['source'] === 'invoice';
        $type = $purchase ? 'buy' : $order['service_type'];
        $code = $purchase ? $order['id_invoice'] : 'S-' . $order['service_id'];
        $amount = $purchase ? $order['price_product'] : ($order['payable_amount'] ?? $order['service_price']);
        $recordedAmount = !$purchase && $type === 'extend_user' && $order['payable_amount'] === null;
        $method = $labels['wallet'];
        $state = 'paidWallet';
    }

    $delivery = customerOrderDelivery($order, $type);
    $lines = [
        '🔹 <b>' . ($labels[$type] ?? $labels['payment']) . '</b> · ' . $esc($method),
        sprintf($labels['tracking'], $esc($code)),
        sprintf($labels['date'], (int) $order['created'] > 0 ? jdate('Y/m/d H:i', (int) $order['created']) : $labels['dateUnknown']),
        sprintf($labels[$recordedAmount ? 'recordedAmount' : 'amount'], number_format((float) $amount)),
        $labels[$state],
    ];
    if ($delivery !== null && isset($labels[$delivery])) {
        $lines[] = $labels[$delivery];
    }
    if ($order['service_name'] !== null && $order['service_name'] !== '') {
        $lines[] = sprintf($labels['serviceName'], $esc($order['service_name']));
    }
    return implode("\n", $lines);
}

function customerOrderNextAction(array $order, array $labels, bool $supportEnabled): ?array
{
    $payment = $order['source'] === 'payment';
    $id = (int) ($order['payment_id'] ?? 0);
    $status = strtolower((string) $order['payment_Status']);
    $method = $order['Payment_Method'];
    if ($payment && $status === 'unpaid'
        && (($method === 'DigiPay credit' && digipayCheckoutEnabled() && preg_match('/\A[a-f0-9]{20}\z/', $order['id_order']))
            || customerPaymentUrl($order['checkout_url']) !== null
            || (in_array($method, ['cart to cart', 'arze digital offline'], true) && (int) $order['message_id'] > 0))) {
        return ['text' => $labels['continuePayment'], 'callback_data' => "trackresume:$id", 'style' => 'primary'];
    }
    if ($payment && $status === 'waiting') {
        return ['text' => $labels['refresh'], 'callback_data' => "trackpay:$id"];
    }
    $type = $payment ? trackedPaymentType($order) : ($order['source'] === 'invoice' ? 'buy' : $order['service_type']);
    $delivery = customerOrderDelivery($order, $type);
    if (in_array($delivery, ['buyReady', 'extend_userReady', 'extra_userReady', 'extra_time_userReady'], true)) {
        $invoice = $order['view_invoice_id'];
        $visible = in_array($order['view_invoice_status'], CUSTOMER_VISIBLE_SERVICE_STATUSES, true);
        $suffix = $order['view_invoice_status'] === 'archivedbyuser' ? ':archived:1' : '';
        if ($invoice !== null && preg_match('/\A\w+\z/', $invoice) && ($visible || $suffix !== '')
            && strlen("product_$invoice$suffix") <= 64) {
            return ['text' => $labels['viewService'], 'callback_data' => "product_$invoice$suffix", 'style' => 'primary'];
        }
    }
    if (in_array($delivery, ['topupReady', 'walletRefunded', 'walletCredited'], true)) {
        return ['text' => $labels['viewWallet'], 'callback_data' => 'account'];
    }
    return $supportEnabled ? ['text' => $labels['support'], 'callback_data' => 'supportbtns'] : null;
}

function resumeCustomerPayment(PDO $pdo, string $owner, int $paymentId, array $messages): bool
{
    $statement = $pdo->prepare("SELECT id_order, Payment_Method, checkout_url, message_id, price, fee_amount, gross_amount FROM payment_report
        WHERE id = ? AND id_user = ? AND payment_Status = 'Unpaid' AND COALESCE(bottype, '') = ''");
    $statement->execute([$paymentId, $owner]);
    $payment = $statement->fetch(PDO::FETCH_ASSOC);
    if (!$payment) {
        return false;
    }
    $labels = $messages['users']['orderTracking'];
    $order = $payment['id_order'];
    $method = $payment['Payment_Method'];
    $keyboard = [];
    if ($method === 'DigiPay credit' && preg_match('/\A[a-f0-9]{20}\z/', $order)) {
        if (!digipayCheckoutEnabled()) {
            return false;
        }
        [$text, $markup] = digipayTermsView($payment, $messages['users']['checkout']);
        sendmessage($owner, $text, $markup, 'HTML');
        return true;
    } elseif (($url = customerPaymentUrl($payment['checkout_url'])) !== null) {
        if ($method === 'Currency Rial 3') {
            step('getvoocherx', $owner);
            savedata('clear', 'id_payment', $order);
        }
        $keyboard[] = [['text' => $labels['continuePayment'], 'url' => $url, 'style' => 'primary']];
    } elseif (in_array($method, ['cart to cart', 'arze digital offline'], true) && (int) $payment['message_id'] > 0) {
        $receipt = $method === 'cart to cart' ? 'sendresidcart-' : 'sendresidarze-';
        $button = $method === 'cart to cart' ? 'paidSendReceipt' : 'sendDepositLink';
        $response = telegram('copyMessage', [
            'chat_id' => $owner, 'from_chat_id' => $owner, 'message_id' => (int) $payment['message_id'],
            'reply_markup' => json_encode(['inline_keyboard' => [[
                ['text' => $messages['keyboard'][$button], 'callback_data' => $receipt . $order],
            ]]]),
        ]);
        return !empty($response['ok']);
    } else {
        return false;
    }
    sendmessage($owner, sprintf($labels['tracking'], htmlspecialchars($order, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
        json_encode(['inline_keyboard' => $keyboard]), 'HTML');
    return true;
}

function customerOrderReceiptKeyboard(array $labels, int $paymentId): string
{
    return json_encode(['inline_keyboard' => [[
        ['text' => $labels['button'], 'callback_data' => 'trackpay:' . $paymentId, 'style' => 'primary'],
    ]]]);
}

const REPEATED_DIGIPAY_RECEIPT = "p.Payment_Method = 'DigiPay credit' AND (
    EXISTS (SELECT 1 FROM payment_receipt_photo photo
        WHERE photo.photo_key = UNHEX(SHA2(CONCAT('file:', NULLIF(p.receipt_file_id, '')), 256))
        AND photo.payment_id <> p.id)
    OR EXISTS (SELECT 1 FROM payment_receipt_photo photo
        WHERE photo.photo_key = UNHEX(SHA2(CONCAT('unique:', p.receipt_file_unique_id), 256))
        AND photo.payment_id <> p.id)
)";

function repeatedDigiPayReceipt(PDO $pdo, int $id): bool
{
    $statement = $pdo->prepare('SELECT ' . REPEATED_DIGIPAY_RECEIPT . ' FROM payment_report p WHERE p.id = ?');
    $statement->execute([$id]);
    return (bool) $statement->fetchColumn();
}

function saveCustomerPaymentReceipt(PDO $pdo, array $payment, string $owner, ?string $receiptReference = null,
    ?string $receiptFileId = null, ?string $receiptFileUniqueId = null): bool
{
    $receiptFileUniqueId = $receiptFileUniqueId !== null && strlen($receiptFileUniqueId) <= 128 && $receiptFileUniqueId !== ''
        ? $receiptFileUniqueId : null;
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare("UPDATE payment_report SET payment_Status = 'waiting', at_updated = ?,
                dec_not_confirmed = COALESCE(?, dec_not_confirmed), receipt_file_id = COALESCE(?, receipt_file_id),
                receipt_file_unique_id = CASE WHEN ? IS NULL THEN receipt_file_unique_id ELSE ? END
            WHERE id = ? AND id_user = ? AND Payment_Method = ? AND payment_Status IN ('Unpaid', 'waiting')");
        $statement->execute([date('Y/m/d H:i:s'), $receiptReference, $receiptFileId, $receiptFileId, $receiptFileUniqueId,
            $payment['id'], $owner, $payment['Payment_Method']]);
        if ($statement->rowCount() !== 1) {
            return false;
        }
        // Pin a first receipt to manual review even if another order finishes during the timer.
        if ($payment['Payment_Method'] === 'cart to cart') {
            $policy = cardPolicy();
            $kind = cardKind($payment);
            $manual = !$kind || !$policy[$kind];
            $hold = $manual || $policy['mode'] === 'off' || !card_autoconfirm_allowed($owner)
                || !cardHistoryAllows($pdo,$owner,$policy);
            $scan = $policy['similarity'] || $policy['ocr'] ? 'queued' : null;
            cardQuery($pdo, "UPDATE payment_report SET receipt_scan=?,receipt_hash=NULL,receipt_ref=NULL,
                receipt_origin=CASE WHEN ?=1 THEN 'hold' ELSE receipt_origin END WHERE id=?",
                [$scan,(int)$hold,$payment['id']]);
        }
        if ($receiptFileId !== null && $receiptFileId !== '') {
            $insert = $pdo->prepare('INSERT INTO payment_receipt_photo (photo_key, payment_id) VALUES (UNHEX(?), ?)
                ON DUPLICATE KEY UPDATE payment_receipt_photo.payment_id = payment_receipt_photo.payment_id');
            $insert->execute([hash('sha256', 'file:' . $receiptFileId), $payment['id']]);
            if ($receiptFileUniqueId !== null) {
                $insert->execute([hash('sha256', 'unique:' . $receiptFileUniqueId), $payment['id']]);
            }
        }
        $pdo->commit();
    } catch (PDOException $error) {
        error_log('Could not store payment receipt for payment record ' . (int) $payment['id']);
        return false;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    clearSelectCache('payment_report');
    return true;
}

function showCustomerOrders(PDO $pdo, string $owner, int $messageId, array $messages, int $page, ?int $paymentId, bool $supportEnabled): void
{
    $labels = $messages['users']['orderTracking'];
    $orders = customerOrderRows($pdo, $owner, $messages['common']['labels']['testServiceName'], $page, $paymentId);
    $hasNext = count($orders) > 5;
    $text = $labels['title'];
    $rows = [];
    if ($orders === []) {
        $text .= "\n\n" . ($paymentId === null ? $labels['empty'] : $labels['unavailable']);
    } else {
        foreach (array_slice($orders, 0, 5) as $order) {
            $text .= "\n\n" . customerOrderText($order, $labels);
        }
    }
    if ($paymentId !== null) {
        if ($orders !== []) {
            $action = customerOrderNextAction($orders[0], $labels, $supportEnabled);
            if ($action !== null && $action['callback_data'] !== "trackpay:$paymentId") {
                $rows[] = [$action];
            }
            $rows[] = [['text' => $labels['refresh'], 'callback_data' => 'trackpay:' . $paymentId, 'style' => 'primary']];
        }
        $rows[] = [['text' => $labels['button'], 'callback_data' => 'trackorders:1']];
    } else {
        $pageButtons = [];
        if ($page > 1) {
            $pageButtons[] = ['text' => $messages['users']['page']['previous'], 'callback_data' => 'trackorders:' . ($page - 1)];
        }
        if ($hasNext) {
            $pageButtons[] = ['text' => $messages['users']['page']['next'], 'callback_data' => 'trackorders:' . ($page + 1)];
        }
        if ($pageButtons !== []) {
            $rows[] = $pageButtons;
        }
    }
    $rows[] = [['text' => $messages['textbot']['accountWallet'], 'callback_data' => 'account']];
    Editmessagetext($owner, $messageId, $text, json_encode(['inline_keyboard' => $rows]), 'HTML');
}
