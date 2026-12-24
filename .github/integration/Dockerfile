FROM php:8.3-cli
RUN docker-php-ext-install pdo_mysql
WORKDIR /test
COPY function.php panels.php telegram_webhook.php payment_delivery.php payment_checkout.php customer_orders.php admin_receipts.php admin_digipay.php ./
COPY backend/ backend/
COPY panels/Api/nodex.php panels/Api/
COPY panels/Drivers/NodeX.php panels/Drivers/
COPY panels/PanelAccounts.php panels/PanelRenewals.php panels/
COPY panels/BasePanelDriver.php panels/PanelRegistry.php panels/
COPY lang/en.php lang/
COPY .github/integration/*.php .github/integration/schema.sql ./
RUN mkdir vendor && touch vendor/autoload.php config.php && \
    printf '%s\n' '<?php' "require 'panels/Api/nodex.php';" "require 'panels/BasePanelDriver.php';" "require 'panels/PanelRegistry.php';" > panels/bootstrap.php
USER www-data
CMD ["sh", "-ec", "php -S 127.0.0.1:8089 router.php >/tmp/http.log 2>&1 & php scenario.php"]
