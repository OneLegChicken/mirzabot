<?php

function nowPayments($payment, $price_amount, $order_id, $order_description)
{
    global $domainhosts;
    $apinowpayments = config_get('pay', "marchent_tronseller");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://api.nowpayments.io/v1/' . $payment,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => 7000,
        CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => 1,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => array(
            'x-api-key:' . $apinowpayments,
            'Content-Type: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'price_amount' => $price_amount,
        'price_currency' => 'usd',
        'order_id' => $order_id,
        'order_description' => $order_description,
        'ipn_callback_url' => "https://" . $domainhosts . "/payment/nowpayment.php"
    ]));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function StatusPayment($paymentid)
{
    $apinowpayments = config_get('pay', "marchent_tronseller");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://api.nowpayments.io/v1/payment/' . $paymentid,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_HTTPHEADER => array(
            'x-api-key:' . $apinowpayments
        ),
    ));
    $response = curl_exec($curl);
    $response = json_decode($response, true);
    return $response;
}

function cubepayFeeValue()
{
    $raw = config_get('pay', "feeternado") ?? '0';

    return (float) str_replace([',', '،'], '', (string) $raw);
}
function cubepayApplyFee($base, $fee)
{
    $base = intval($base);
    if ($fee <= 0) {
        return $base;
    }

    return $fee <= 100
        ? (int) ceil($base * (1 + $fee / 100))
        : $base + (int) round($fee);
}
function cubepayPayableAmount($price)
{
    $status = config_get('pay', "feestatusternado") ?? 'offfeeternado';
    if ($status !== 'onfeeternado') {
        return intval($price);
    }

    return cubepayApplyFee($price, cubepayFeeValue());
}
function abangatewayEndpoint(): ?string
{
    $endpoint = trim((string) getPaySettingValue('endpointiranpay4', ''));
    if ($endpoint === '' || $endpoint === '0') {
        return null;
    }

    $parts = parse_url($endpoint);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
        return null;
    }

    return rtrim($endpoint, '/');
}

function abangatewayCardInvoice($pay, $order_id)
{
    global $textbotlang;

    $number = preg_replace('/\D/', '', (string) ($pay['card']['number'] ?? ''));
    $rial = intval($pay['payable_rial'] ?? 0);
    $toman = intval($pay['payable_toman'] ?? 0);
    $minutes = intval($pay['minutes_left'] ?? 0);
    if (empty($pay['card_in_bot']) || $number === '' || $rial < 1 || $toman < 1 || $minutes < 1) {
        return null;
    }

    $holder = htmlspecialchars(trim((string) ($pay['card']['holder'] ?? '')), ENT_QUOTES, 'UTF-8');
    $bank = trim((string) ($pay['card']['bank'] ?? ''));
    if ($bank !== '') {
        $holder .= ' (' . htmlspecialchars($bank, ENT_QUOTES, 'UTF-8') . ')';
    }

    $lang = $textbotlang['users']['Balance'];
    return [
        'text' => sprintf($lang['abangatewayCardInvoice'], $order_id, $number, $holder, number_format($toman), $rial, $toman, $minutes),
        'keyboard' => json_encode([
            'inline_keyboard' => [
                [['text' => $textbotlang['keyboard']['copyCardNumber'], 'copy_text' => ['text' => $number]]],
                [
                    ['text' => $textbotlang['keyboard']['abangatewayCopyRial'], 'copy_text' => ['text' => (string) $rial]],
                    ['text' => $textbotlang['keyboard']['abangatewayCopyToman'], 'copy_text' => ['text' => (string) $toman]],
                ],
                [['text' => $lang['payments'], 'url' => $pay['payment_link']]],
            ],
        ]),
    ];
}

function createPayiranpay4($price, $order_id, $user_id)
{
    global $domainhosts;

    $api_key = trim((string) getPaySettingValue('apiiranpay4', ''));
    $endpoint = abangatewayEndpoint();
    if ($api_key === '' || $api_key === '0' || $endpoint === null) {
        return ['success' => false, 'message' => 'iranpay4: key or endpoint is unset'];
    }

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => $endpoint . '/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $api_key,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => intval($price),
            'order_id' => $order_id,
            'user_id' => (string) $user_id,
            'callback_url' => "https://$domainhosts/payment/iranpay4.php",
        ], JSON_UNESCAPED_UNICODE),
    ]);

    $response = curl_exec($curl);
    if ($response === false) {
        return ['success' => false, 'message' => 'iranpay4: gateway unreachable'];
    }

    return json_decode($response, true) ?: ['success' => false, 'message' => 'iranpay4: bad response'];
}

function cubepay($order_id, $price, $customer_user_id)
{
    global $domainhosts;
    $token_cubepay = config_get('pay', "apiternado");
    $amount_toman = cubepayPayableAmount($price);
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://cubevps.ir/pay/create-order.php',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token_cubepay
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'price_amount' => $amount_toman,
        'order_id' => $order_id,
        'callback_url' => "https://$domainhosts/payment/iranpay2.php",
        'redirect_after_payment' => false,
        'customer_user_id' => (string) $customer_user_id,
    ], JSON_UNESCAPED_UNICODE));

    $response = curl_exec($curl);

    $decoded = json_decode($response, true);
    if (is_array($decoded) && empty($decoded['payment_link']) && !empty($decoded['pay_page_url'])) {
        $decoded['payment_link'] = $decoded['pay_page_url'];
    }

    return $decoded;
}

function cubepayCardDetailsText($payment)
{
    global $textbotlang;

    if (empty($payment['show_card_in_bot']) || empty($payment['card']['number'])) {
        return null;
    }

    $amount  = intval($payment['pay_amount_toman'] ?? 0);
    $minutes = intval($payment['expires_in_minutes'] ?? 0);
    if ($amount < 1 || $minutes < 1) {
        return null;
    }

    $holder = trim((string) ($payment['card']['holder'] ?? ''));
    if ($holder === '') {
        $holder = '-';
    }

    $template = $textbotlang['users']['Balance']['cubepayCardDetails'] ?? '';
    if ($template === '') {
        return null;
    }

    return sprintf(
        $template,
        htmlspecialchars((string) $payment['card']['number'], ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($holder, ENT_QUOTES, 'UTF-8'),
        number_format($amount),
        $minutes
    );
}

function createInvoice($amount)
{
    $PaySetting = config_get('pay', "apiiranpay");
    $walletaddress = config_get('pay', "walletaddress");

    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://pay.melorinabeauty.com/api/factor/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => array('amount' => $amount, 'address' => $walletaddress, 'base' => 'trx'),
        CURLOPT_HTTPHEADER => array(
            'Authorization: Token ' . $PaySetting
        ),
    ));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function verifpay($id)
{
    $PaySetting = config_get('pay', "apiiranpay");
    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://pay.melorinabeauty.com/api/factor/status?id=' . $id,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_HTTPHEADER => array(
            'Authorization: Token ' . $PaySetting
        ),
    ));

    $response = curl_exec($curl);


    return $response;
}
function createInvoiceiranpay1($amount, $id_invoice)
{
    global $domainhosts;
    $PaySetting = config_get('pay', "marchent_floypay");
    $curl = curl_init();
    $amount = intval($amount);
    $data = [
        "ApiKey" => $PaySetting,
        "Hash_id" => $id_invoice,
        "Amount" => $amount . "0",
        "CallbackURL" => "https://$domainhosts/payment/iranpay1.php"
    ];
    curl_setopt_array($curl, array(
        CURLOPT_URL => "https://tetra98.com/api/create_order",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => array(
            'accept: application/json',
            'Content-Type: application/json'
        ),
    ));

    $response = curl_exec($curl);
    return json_decode($response, true);
}

function createPayZarinpal($price, $order_id)
{
    global $domainhosts;
    $marchent_zarinpal = config_get('pay', "merchant_zarinpal");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://payment.zarinpal.com/pg/v4/payment/request.json',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Accept: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        "merchant_id" => $marchent_zarinpal,
        "currency" => "IRT",
        "amount" => $price,
        "callback_url" => "https://$domainhosts/payment/zarinpal.php",
        "description" => $order_id,
        "metadata" => array(
            "order_id" => $order_id
        )
    ]));
    $response = curl_exec($curl);
    return json_decode($response, true);
}
function createPayVariza($price, $order_id)
{
    global $domainhosts;
    $api_token = trim((string) getPaySettingValue('variza_api_token', ''));
    if ($api_token === '' || $api_token === '0') {
        return ['error' => 'variza_api_token not set'];
    }
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => 'https://variza.ir/api/v1/pay',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $api_token,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => (int) $price,
            'return_url' => 'https://' . $domainhosts . '/payment/variza.php?order=' . $order_id,
            'title' => 'Mirza order ' . $order_id,
            'expires_in' => '1h',
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $response = curl_exec($curl);
    if ($response === false) {
        $err = curl_error($curl);
        return ['error' => 'curl: ' . $err];
    }
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['error' => 'invalid json', 'raw' => $response, 'http_code' => $httpCode];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['error' => 'http ' . $httpCode, 'raw' => $response, 'decoded' => $decoded, 'http_code' => $httpCode];
    }
    return $decoded;
}
function createPayaqayepardakht($price, $order_id)
{
    global $domainhosts;
    $merchant_aqayepardakht = config_get('pay', "merchant_id_aqayepardakht");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://panel.aqayepardakht.ir/api/v2/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Accept: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'pin' => $merchant_aqayepardakht,
        'amount' => $price,
        'callback' => $domainhosts . "/payment/aqayepardakht.php",
        'invoice_id' => $order_id,
    ]));
    $response = curl_exec($curl);
    return json_decode($response, true);
}
