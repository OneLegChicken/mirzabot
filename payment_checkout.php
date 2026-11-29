<?php

function digipayCheckoutEnabled(): bool
{
    $qrFileId = trim((string) getPaySettingValue('digipaycredit_qr_file_id', '0'));
    return getPaySettingValue('digipaycredit_status', 'off') === 'on' && $qrFileId !== '' && $qrFileId !== '0';
}

function digipayCheckoutQuote(int $amount): array
{
    $percent = max(0, min(100, (float) getPaySettingValue('digipaycredit_fee_percent', '0')));
    $fee = (int) ceil($amount * $percent / 100);
    $gross = $amount + $fee;
    $minimum = (int) getPaySettingValue('minbalancedigipaycredit', '20000');
    $maximum = (int) getPaySettingValue('maxbalancedigipaycredit', '1000000');
    return [
        'fee' => $fee,
        'gross' => $gross,
        'minimum' => $minimum,
        'maximum' => $maximum,
        'eligible' => $amount > 0 && $gross >= $minimum && $gross <= $maximum,
    ];
}

function digipayCheckoutAmount(array $labels, array $quote): string
{
    return sprintf($labels['digipayFee'], number_format($quote['fee']))
        . "\n" . sprintf($labels['digipayTotal'], number_format($quote['gross']));
}

function customerPaymentUrl(?string $url): ?string
{
    if ($url === null || strlen($url) > 4096 || !filter_var($url, FILTER_VALIDATE_URL)) {
        return null;
    }
    $parts = parse_url($url);
    return strtolower($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
        && !isset($parts['user']) && !isset($parts['pass']) ? $url : null;
}

function digipayTermsView(array $payment, array $labels): array
{
    $terms = trim((string) config_get('pay', 'digipaycredit_help', ''));
    $fee = (int) $payment['fee_amount'];
    $gross = (int) $payment['gross_amount'];
    $quote = ['fee' => $fee, 'gross' => $gross > 0 ? $gross : (int) $payment['price'] + $fee];
    $amounts = sprintf($labels['remaining'], number_format((float) $payment['price']))
        . "\n" . digipayCheckoutAmount($labels, $quote);
    $text = ($terms !== '' ? htmlspecialchars($terms, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n\n" : '')
        . $amounts . "\n\n" . $labels['digipayTermsPrompt'];
    $key = $payment['id_order'];
    return [$text, json_encode(['inline_keyboard' => [
        [['text' => $labels['digipayAccept'], 'callback_data' => "digipayaccept_$key", 'style' => 'primary']],
        [['text' => $labels['digipayCancel'], 'callback_data' => "digipaycancel_$key", 'style' => 'danger']],
    ]])];
}

function cancelDigiPayCheckout(PDO $pdo, int $paymentId, string $owner): ?array
{
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare("SELECT * FROM payment_report WHERE id = ? AND id_user = ?
            AND Payment_Method = 'DigiPay credit' AND payment_Status = 'Unpaid' FOR UPDATE");
        $statement->execute([$paymentId, $owner]);
        $payment = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            return null;
        }

        $order = paymentDeliveryLink($pdo, $payment);
        $pdo->prepare("UPDATE payment_report SET payment_Status = 'expire' WHERE id = ?")->execute([$paymentId]);
        $checkout = [];
        if (($order['type'] ?? null) === 'topup') {
            $checkout = ['step' => 'get_step_payment', 'target' => '0', 'remaining' => (float) $payment['price'], 'total' => null];
        } elseif ($order !== null) {
            $purchase = $order['type'] === 'buy';
            $target = $purchase ? $order['invoice'] : $order['change'];
            if (($target[$purchase ? 'Status' : 'status'] ?? null) === 'unpaid') {
                $table = $purchase ? 'invoice' : 'service_other';
                $key = $purchase ? 'id_invoice' : 'id';
                $pdo->prepare("UPDATE $table SET id_payment = NULL WHERE $key = ? AND id_user = ? AND id_payment = ?")
                    ->execute([$order['target_id'], $owner, $payment['id_order']]);
                $checkout = [
                    'step' => $purchase ? 'get_step_payment_buy' : 'get_step_payment_service',
                    'target' => $order['target_id'], 'remaining' => (float) ($target['payable_amount'] ?? $payment['price']),
                    'total' => (float) $order['order_price'],
                ];
            }
        }
        if ($checkout !== [] && $checkout['remaining'] > 0) {
            $pdo->prepare("UPDATE user SET step = ?, Processing_value = ?, Processing_value_one = ? WHERE id = ?")
                ->execute([$checkout['step'], $checkout['remaining'], $checkout['target'], $owner]);
        } else {
            $checkout = [];
        }
        $pdo->commit();
        foreach (['payment_report', 'invoice', 'service_other', 'user'] as $table) {
            clearSelectCache($table);
        }
        return $checkout;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function paymentCheckoutView(array $labels, string $intro, string $keyboard, float $remaining, ?float $total = null): array
{
    $text = $intro . "\n\n";
    if ($total !== null) {
        $wallet = max(0, min($total, $total - $remaining));
        $text .= sprintf($labels['orderTotal'], number_format($total)) . "\n"
            . sprintf($labels['walletContribution'], number_format($wallet)) . "\n";
        if ($remaining > $total) {
            $text .= sprintf($labels['walletDebt'], number_format($remaining - $total)) . "\n";
        }
    }
    $text .= sprintf($labels[$total === null ? 'topupAmount' : 'remaining'], number_format($remaining));

    $markup = json_decode($keyboard, true);
    foreach ($markup['inline_keyboard'] as $index => $row) {
        if (($row[0]['callback_data'] ?? null) !== 'digipaycredit') {
            continue;
        }
        $quote = digipayCheckoutQuote((int) $remaining);
        if (!$quote['eligible']) {
            $text .= "\n\n" . sprintf($labels['digipayRange'], number_format($quote['minimum']), number_format($quote['maximum']));
            unset($markup['inline_keyboard'][$index]);
            $markup['inline_keyboard'] = array_values($markup['inline_keyboard']);
        }
        break;
    }
    return [$text, json_encode($markup)];
}
