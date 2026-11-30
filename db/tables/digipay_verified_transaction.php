<?php

return [
    'create' => <<<SQL
        merchant_reference VARCHAR(128) CHARACTER SET ascii COLLATE ascii_general_ci PRIMARY KEY,
        payment_id INT UNSIGNED NOT NULL UNIQUE,
        verified_by VARCHAR(32) CHARACTER SET ascii NOT NULL,
        verified_at BIGINT UNSIGNED NOT NULL
        SQL,
];
