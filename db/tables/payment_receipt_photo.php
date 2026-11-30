<?php

return [
    'create' => <<<SQL
        photo_key BINARY(32) NOT NULL,
        payment_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (photo_key, payment_id)
        SQL,
];
