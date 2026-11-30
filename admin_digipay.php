<?php

require_once __DIR__ . '/admin_receipts.php';

const DIGIPAY_REFERENCE_STEP = 'review_digipay_reference';

function normalizedDigiPayReference(string $text): ?string
{
    $text = str_replace(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], str_split('0123456789'),
        convertPersianNumbersToEnglish($text));
    $text = preg_replace('/\p{Cf}/u', '', $text) ?? '';
    $text = preg_replace('/\A\s+|\s+\z/u', '', $text) ?? '';
    return preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:+\/\-]{0,127}\z/', $text) ? $text : null;
}

function digiPayReceiptVersion(array $payment): string
{
    return hash('sha256', serialize([$payment['receipt_file_id'], $payment['receipt_file_unique_id'],
        $payment['price'], $payment['gross_amount']]));
}

function beginDigiPayReview(PDO $pdo, array $payment, string $reviewer, array $labels): void
{
    $amount = recordedPaymentAmount($payment['price'], $payment['fee_amount'], $payment['gross_amount']);
    $text = sprintf($labels['referencePrompt'], $payment['id_order'], number_format($amount));
    if (repeatedDigiPayReceipt($pdo, (int) $payment['id'])) {
        $text .= "\n\n" . $labels['repeatedPhoto'];
    }
    $prompt = sendmessage($reviewer, $text, json_encode(['force_reply' => true]), null);
    $promptId = (int) ($prompt['result']['message_id'] ?? 0);
    if ($promptId <= 0) {
        return;
    }

    $context = json_encode([
        'payment_id' => (int) $payment['id'],
        'receipt' => digiPayReceiptVersion($payment),
        'prompt' => $promptId,
    ], JSON_THROW_ON_ERROR);
    $statement = $pdo->prepare('UPDATE user SET step = ?, Processing_value = ? WHERE id = ?');
    $statement->execute([DIGIPAY_REFERENCE_STEP, $context, $reviewer]);
    clearSelectCache('user');
}

function clearDigiPayReview(PDO $pdo, string $reviewer, string $context): void
{
    $statement = $pdo->prepare("UPDATE user SET step = 'home', Processing_value = 'none'
        WHERE id = ? AND step = ? AND BINARY Processing_value = ?");
    $statement->execute([$reviewer, DIGIPAY_REFERENCE_STEP, $context]);
    clearSelectCache('user');
}

function claimVerifiedDigiPayPayment(PDO $pdo, int $paymentId, string $receiptVersion, string $reference, string $reviewer): array
{
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare("SELECT * FROM payment_report WHERE id = ?
            AND Payment_Method = 'DigiPay credit' AND payment_Status = 'waiting' FOR UPDATE");
        $find->execute([$paymentId]);
        $payment = $find->fetch(PDO::FETCH_ASSOC);
        if (!$payment || !hash_equals(digiPayReceiptVersion($payment), $receiptVersion)) {
            return ['status' => 'referenceStale'];
        }
        if (adminReceiptBlocksStandaloneApproval($pdo, $payment)) {
            return ['status' => 'reviewReceiptsFirst'];
        }

        // Reserve the merchant reference and mark the order as paid in one transaction.
        $reserve = $pdo->prepare('INSERT INTO digipay_verified_transaction
            (merchant_reference, payment_id, verified_by, verified_at) VALUES (?, ?, ?, UNIX_TIMESTAMP())');
        $reserve->execute([$reference, $paymentId, $reviewer]);
        $claim = $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid', fulfillment_status = 'queued',
            delivery_updated_at = UNIX_TIMESTAMP() WHERE id = ? AND payment_Status = 'waiting'");
        $claim->execute([$paymentId]);
        if ($claim->rowCount() !== 1) {
            return ['status' => 'referenceStale'];
        }
        $pdo->commit();
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
            return ['status' => 'duplicateReference'];
        }
        throw $error;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    clearSelectCache('payment_report');
    return ['status' => 'approved', 'payment' => $payment];
}
