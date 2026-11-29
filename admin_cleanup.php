<?php

function manualCleanupPlan(string $trialName, int $now): array
{
    $protectedPayments = "NOT EXISTS (SELECT 1 FROM payment_report p
        WHERE (p.id_order = invoice.id_payment AND p.payment_Status IN ('Unpaid', 'waiting'))
        OR (p.payment_Status = 'paid' AND (
            (p.id_order = invoice.id_payment AND invoice.Status IN ('unpaid', 'Unsuccessful'))
            OR ((p.id_order = invoice.id_payment OR p.delivery_invoice_id = invoice.id_invoice)
                AND p.fulfillment_status IN ('queued', 'processing', 'pending', 'review')))))";
    $inactive = "Status IN ('disabled', 'disabledn', 'disablebyadmin') AND $protectedPayments";

    return [
        'unpaid' => ['invoice', "Status IN ('unpaid', 'Unsuccessful') AND name_product != ?
            AND CAST(time_sell AS UNSIGNED) < ? AND $protectedPayments", [$trialName, $now - 86400]],
        'inactive' => ['invoice', "$inactive AND name_product != ?", [$trialName]],
        'byAdmin' => ['invoice', "Status = 'removebyadmin' AND $protectedPayments", []],
        'trials' => ['invoice', "$inactive AND name_product = ?", [$trialName]],
        'byCustomer' => ['invoice', "Status = 'removebyuser' AND $protectedPayments", []],
        'depleted' => ['invoice', "Status IN ('removeTime', 'removevolume') AND $protectedPayments", []],
        'payments' => ['payment_report', "payment_Status = 'expire'", []],
        'logs' => ['logs_api', 'time < ?', [date('Y/m/d H:i:s', $now - 7 * 86400)]],
    ];
}

function cleanupSettingsView(array $setting, array $messages): array
{
    $labels = $messages['Admin']['cleanup'];
    $flags = json_decode((string) ($setting['cron_status'] ?? ''), true) ?: [];
    $timeState = empty($flags['remove']) ? $labels['off'] : $labels['on'];
    $volumeState = empty($flags['remove_volume']) ? $labels['off'] : $labels['on'];
    $text = $labels['title'] . "\n\n"
        . sprintf($labels['time'], $timeState, (int) ($setting['removedayc'] ?? 0)) . "\n"
        . sprintf($labels['volume'], $volumeState, (int) ($setting['cronvolumere'] ?? 0)) . "\n\n"
        . sprintf($labels['trialRule'], NODEX_TRIAL_RETENTION_HOURS);
    return [$text, json_encode(['inline_keyboard' => [
        [['text' => $labels['preview'], 'callback_data' => 'cleanuppreview', 'style' => 'primary']],
        [['text' => $labels['editSettings'], 'callback_data' => 'featurecat-cron']],
        [['text' => $messages['Admin']['backAdminBtn'], 'callback_data' => 'admin']],
    ]])];
}

function manualCleanupPreview(PDO $pdo, array $plan, array $messages): array
{
    $labels = $messages['Admin']['cleanup'];
    $lines = [$labels['previewTitle'], $labels['previewNotice'], ''];
    foreach ($plan as $key => [$table, $conditions, $parameters]) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $conditions");
        $stmt->execute($parameters);
        $lines[] = sprintf($labels[$key], (int) $stmt->fetchColumn());
    }
    return [implode("\n", $lines), json_encode(['inline_keyboard' => [
        [['text' => $messages['keyboard']['confirmOptimize'], 'callback_data' => 'cleanupconfirm', 'style' => 'danger']],
        [['text' => $labels['button'], 'callback_data' => 'cleanupsettings']],
    ]])];
}

function runManualCleanup(PDO $pdo, array $plan): array
{
    $pdo->beginTransaction();
    try {
        [, $conditions, $parameters] = $plan['unpaid'];
        $stmt = $pdo->prepare("SELECT id_user, discount_code FROM invoice WHERE $conditions
            AND discount_code IS NOT NULL AND discount_code <> '' FOR UPDATE");
        $stmt->execute($parameters);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
            releaseDiscountCode($order['discount_code'], $order['id_user']);
        }
        $counts = [];
        foreach ($plan as [$table, $conditions, $parameters]) {
            $stmt = $pdo->prepare("DELETE FROM $table WHERE $conditions");
            $stmt->execute($parameters);
            $counts[] = $stmt->rowCount();
        }
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    foreach (['invoice', 'payment_report', 'logs_api'] as $table) {
        clearSelectCache($table);
    }
    return $counts;
}
