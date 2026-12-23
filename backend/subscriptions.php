<?php

function serviceStatusChip($status, $panelStatus = null)
{
    $chips = [
        'active' => ' 🟢',
        'sendedwarn' => ' ⚠️',
        'send_on_hold' => ' ⏸️',
        'end_of_time' => ' ⌛️',
        'end_of_volume' => ' 📊',
        'expired' => ' ⌛️',
        'limited' => ' 📊',
        'on_hold' => ' ⏸️',
        'disabled' => ' 🔴',
        'deactivev' => ' 🔴',
    ];
    return $chips[$panelStatus ?? $status] ?? '';
}

const CUSTOMER_VISIBLE_SERVICE_STATUSES = ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'];
const NODEX_TRIAL_RETENTION_HOURS = 72;

function customerServiceFilterCondition(string $filter): string
{
    $visible = "Status IN ('" . implode("','", CUSTOMER_VISIBLE_SERVICE_STATUSES) . "')";
    return match ($filter) {
        'active' => "$visible AND (panel_status = 'active' OR (panel_status IS NULL AND Status IN ('active','sendedwarn')))",
        'renewal' => "$visible AND (panel_status IN ('expired','limited') OR (panel_status IS NULL AND Status IN ('end_of_time','end_of_volume')))",
        'archived' => "Status = 'archivedbyuser'",
        default => $visible,
    };
}

function restoreCustomerArchivedService(PDO $pdo, array $invoice, string $owner): bool
{
    $panelStatus = invoicePanelStatus($invoice);
    $status = match ($panelStatus) {
        'expired' => 'end_of_time',
        'limited' => 'end_of_volume',
        'on_hold' => 'send_on_hold',
        default => 'active',
    };
    $restore = $pdo->prepare("UPDATE invoice SET Status = ?, panel_status = ?
        WHERE id_invoice = ? AND id_user = ? AND Status = 'archivedbyuser'");
    $restore->execute([$status, $panelStatus, $invoice['id_invoice'], $owner]);
    if ($restore->rowCount() !== 1) {
        return false;
    }
    clearSelectCache('invoice');
    return true;
}

function invoicePanelStatus(array $invoice): string
{
    return $invoice['panel_status'] ?? match ($invoice['Status']) {
        'active', 'sendedwarn' => 'active',
        'end_of_time' => 'expired',
        'end_of_volume' => 'limited',
        'send_on_hold' => 'on_hold',
        default => 'Unknown',
    };
}

function rememberInvoicePanelSnapshot(array $invoice, array $service): void
{
    global $pdo;
    $status = $service['status'] ?? null;
    if (!array_key_exists('panel_checked_at', $invoice)
        || !in_array($status, ['active', 'expired', 'limited', 'on_hold', 'disabled', 'deactivev'], true)) {
        return;
    }

    $previousStatus = $invoice['panel_status'];
    $previousExpiry = $invoice['panel_expires_at'] === null ? null : (int) $invoice['panel_expires_at'];
    $previousCheck = $invoice['panel_checked_at'] === null ? null : (int) $invoice['panel_checked_at'];
    $checkedAt = time();
    $expiry = $previousExpiry;
    if (array_key_exists('expire', $service)) {
        if ($service['expire'] === null) {
            $expiry = 0;
        } elseif (is_numeric($service['expire']) && $service['expire'] >= 0) {
            $expiry = (int) $service['expire'];
        }
    }
    if ($previousStatus === $status && $previousExpiry === $expiry && $previousCheck === $checkedAt) {
        return;
    }

    try {
        $statement = $pdo->prepare("UPDATE invoice SET panel_status = ?, panel_expires_at = ?, panel_checked_at = ?
            WHERE id_invoice = ? AND Service_location = ? AND username = ?
              AND panel_status <=> ? AND panel_expires_at <=> ? AND panel_checked_at <=> ?");
        $statement->execute([$status, $expiry, $checkedAt, $invoice['id_invoice'], $invoice['Service_location'],
            $invoice['username'], $previousStatus, $previousExpiry, $previousCheck]);
        if ($statement->rowCount() > 0) {
            clearSelectCache('invoice');
        }
    } catch (PDOException $e) {
        error_log('Could not save the last known service status and expiry.');
    }
}
