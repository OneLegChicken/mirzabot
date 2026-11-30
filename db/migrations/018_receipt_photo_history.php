<?php

return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('payment_receipt_photo') || !$schema->hasColumn('payment_report', 'receipt_file_id')
        || config_get('pay', 'receipt_photo_history_imported') === '1') {
        return;
    }
    $pdo->exec("INSERT INTO payment_receipt_photo (photo_key, payment_id)
        SELECT UNHEX(SHA2(CONCAT('file:', receipt_file_id), 256)), id FROM payment_report
        WHERE receipt_file_id IS NOT NULL AND receipt_file_id <> ''
        ON DUPLICATE KEY UPDATE payment_receipt_photo.payment_id = payment_receipt_photo.payment_id");
    config_set('pay', 'receipt_photo_history_imported', '1');
};
