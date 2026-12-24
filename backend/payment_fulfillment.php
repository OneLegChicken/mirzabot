<?php

function DirectPayment($order_id, $image = 'images.jpg', bool $retry = false): bool
{
    global $pdo, $textbotlang;
    $payment = select('payment_report', '*', 'id_order', $order_id, 'select');
    if (!$payment || $payment['payment_Status'] !== 'paid' || $payment['fulfillment_status'] !== 'queued') {
        return false;
    }
    $id = (int) $payment['id'];
    if (!paymentDeliveryLock($pdo, $id)) {
        return false;
    }
    try {
        $context = preparePaymentDelivery($pdo, $id, $textbotlang);
        if ($context !== null && fulfillPreparedPayment($context, $image, $retry)) {
            return true;
        }
    } catch (Throwable $e) {
        paymentDeliveryNote($pdo, $id, 'processing', 'review', 'interrupted');
        paymentDeliveryNote($pdo, $id, 'queued', 'queued', 'preparation_failed');
        error_log('Payment delivery interrupted for payment record ' . $id);
        $current = select('payment_report', 'fulfillment_status', 'id', $id, 'select');
        if (in_array($current['fulfillment_status'] ?? null, ['fulfilled', 'wallet_refunded'], true)) {
            return true;
        }
    } finally {
        releasePaymentDeliveryLock($pdo, $id);
    }
    if (!$retry) {
        $tracking = $textbotlang['users']['orderTracking'];
        $markup = json_encode(['inline_keyboard' => [[
            ['text' => $tracking['button'], 'callback_data' => 'trackpay:' . $id, 'style' => 'primary'],
        ]]]);
        sendmessage($payment['id_user'], $tracking['deliveryReview'], $markup, 'HTML');
    }
    return false;
}

function paymentDeliveryPanelFailure(PDO $pdo, array $payment, $result): bool
{
    if (is_array($result) && ($result['delivery_safe_retry'] ?? false) === true
        && settlePaymentDelivery($pdo, $payment, 'queued')) {
        return false;
    }
    paymentDeliveryNote($pdo, (int) $payment['id'], 'processing', 'review', 'panel_outcome');
    return false;
}

function fulfillPreparedPayment(array $context, string $image, bool $retry): bool
{
    global $pdo, $ManagePanel, $textbotlang, $keyboardextendfnished, $keyboard, $Confirm_pay, $from_id, $message_id;
    $Payment_report = $context['payment'];
    $Balance_id = $context['buyer'];
    $orderType = $context['type'];
    $orderPrice = $context['order_price'];
    $get_invoice = $nameloc = $context['invoice'];
    $service_order = $context['change'];
    $serviceParams = $context['params'];
    $marzban_list_get = $context['panel'];
    if ($context['status'] === 'wallet_refunded') {
        sendmessage($Balance_id['id'], $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
        sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format((int) $Payment_report['price'])), $keyboard, 'HTML');
        return true;
    }
    $buyreport = config_get('topic', "buyreport");
    $admin_ids = select("admin", "id_admin", null, null, "FETCH_COLUMN");
    $otherservice = config_get('topic', "otherservice");
    $otherreport = config_get('topic', "otherreport");
    $porsantreport = config_get('topic', "porsantreport");
    $setting = config_all('setting');
    $format_price_cart = number_format($Payment_report['price']);
    if (!$retry) {
        $pdo->prepare("UPDATE user SET Processing_value = '0', Processing_value_one = '0', Processing_value_tow = '0', Processing_value_four = '0' WHERE id = ?")
            ->execute([$Balance_id['id']]);
        clearSelectCache('user');
    }
    if ($orderType == "buy") {
        $info_product = $context['product'];
        $username_ac = $get_invoice['username'];
        $date = strtotime("+" . $get_invoice['Service_time'] . "days");
        if (intval($get_invoice['Service_time']) == 0) {
            $timestamp = 0;
        } else {
            $timestamp = strtotime(date("Y-m-d H:i:s", $date));
        }
        $datac = array(
            'expire' => $timestamp,
            'data_limit' => $get_invoice['Volume'] * pow(1024, 3),
            'from_id' => $Balance_id['id'],
            'username' => $Balance_id['username'],
            'type' => 'buy'
        );
        $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], $info_product['code_product'], $username_ac, $datac, $get_invoice['id_invoice']);
        if (!is_array($dataoutput) || empty($dataoutput['username'])) {
            return paymentDeliveryPanelFailure($pdo, $Payment_report, $dataoutput);
        }
        $manualInfo = in_array($marzban_list_get['type'], ['Manualsale', 'ibsng', 'mikrotik'], true)
            ? (string) ($dataoutput['subscription_url'] ?? '') : null;
        if (!settlePaymentDelivery($pdo, $Payment_report, 'fulfilled', $manualInfo)) {
            throw new RuntimeException('Could not complete delivered purchase');
        }
        $Shoppinginfo = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['keyboard']['viewTutorial'], 'callback_data' => "helpbtn"],
                ]
            ]
        ]);
        $output_config_link = "";
        $config = "";
        if ($marzban_list_get['config'] == "onconfig" && is_array($dataoutput['configs'])) {
            foreach ($dataoutput['configs'] as $link) {
                $config .= "\n" . $link;
            }
        }
        $output_config_link = $marzban_list_get['sublink'] == "onsublink" ? $dataoutput['subscription_url'] : "";
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "Manualsale" ? $textbotlang['textbot']['manual'] : $textbotlang['textbot']['afterPay'];
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "WGDashboard" ? $textbotlang['textbot']['wgDashboard'] : $textbotlang['textbot']['afterPay'];
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik" ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterPay'];
        if (intval($get_invoice['Service_time']) == 0)
            $get_invoice['Service_time'] = $textbotlang['users']['status']['unlimited'];
        $textcreatuser = str_replace('{username}', $dataoutput['username'], $textbotlang['textbot']['afterPay']);
        $textcreatuser = str_replace('{name_service}', $get_invoice['name_product'], $textcreatuser);
        $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
        $textcreatuser = str_replace('{day}', $get_invoice['Service_time'], $textcreatuser);
        $textcreatuser = str_replace('{volume}', $get_invoice['Volume'], $textcreatuser);
        $textcreatuser = str_replace('{config}', "<code>{$output_config_link}</code>", $textcreatuser);
        $textcreatuser = str_replace('{links}', $config, $textcreatuser);
        $textcreatuser = str_replace('{links2}', "{$output_config_link}", $textcreatuser);
        if ($marzban_list_get['type'] == "Manualsale" || $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") {
            $textcreatuser = str_replace('{password}', $dataoutput['subscription_url'], $textcreatuser);
        }
        sendMessageService($marzban_list_get, $dataoutput['configs'], $output_config_link, $dataoutput['username'], $Shoppinginfo, $textcreatuser, $get_invoice['id_invoice'], $get_invoice['id_user'], $image, wireguard: $dataoutput['wireguard'] ?? []);
        if (!empty($get_invoice['discount_code'])) {
            $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsed'], $Balance_id['username'], $Balance_id['id'], $get_invoice['discount_code']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $otherreport,
                    'text' => $text_report,
                ]);
            }
        }
        $affiliatescommission = select("affiliates", "*", null, null, "select");
        $marzbanporsant_one_buy = select("affiliates", "*", null, null, "select");
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE name_product != :name_product  AND id_user = :id_user AND Status != 'Unpaid'");
        $stmt->bindParam(':id_user', $Balance_id['id']);
        $stmt->bindParam(':name_product', $textbotlang['common']['labels']['testServiceName']);
        $stmt->execute();
        $countinvoice = $stmt->rowCount();
        if ($affiliatescommission['status_commission'] == "oncommission" && ($Balance_id['affiliates'] != null && intval($Balance_id['affiliates']) != 0)) {
            if ($marzbanporsant_one_buy['porsant_one_buy'] == "on_buy_porsant") {
                if ($countinvoice <= 1) {
                    $result = ($orderPrice * $setting['affiliatespercentage']) / 100;
                    $user_Balance = select("user", "*", "id", $Balance_id['affiliates'], "select");
                    if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['affiliates'], $admin_ids)) {
                        sendmessage($Balance_id['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                        $scorenew = $user_Balance['score'] + 2;
                        update("user", "score", $scorenew, "id", $Balance_id['affiliates']);
                    }
                    $dateacc = date('Y/m/d H:i:s');
                    addBalance($Balance_id['affiliates'], $result);
                    $result = number_format($result);
                    $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidFn'], $result);
                    $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidFn'], $result, $Balance_id['affiliates'], $Balance_id['id'], $dateacc);
                    if (strlen($setting['Channel_Report']) > 0) {
                        telegram('sendmessage', [
                            'chat_id' => $setting['Channel_Report'],
                            'message_thread_id' => $porsantreport,
                            'text' => $textreportport,
                            'parse_mode' => "HTML"
                        ]);
                    }
                    sendmessage($Balance_id['affiliates'], $textadd, null, 'HTML');
                }
            } else {

                $result = ($orderPrice * $setting['affiliatespercentage']) / 100;
                $user_Balance = select("user", "*", "id", $Balance_id['affiliates'], "select");
                if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['affiliates'], $admin_ids)) {
                    sendmessage($Balance_id['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                    $scorenew = $user_Balance['score'] + 2;
                    update("user", "score", $scorenew, "id", $Balance_id['affiliates']);
                }
                $dateacc = date('Y/m/d H:i:s');
                addBalance($Balance_id['affiliates'], $result);
                $result = number_format($result);
                $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidFn2'], $result);
                $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidFn2'], $result, $Balance_id['affiliates'], $Balance_id['id'], $dateacc);
                if (strlen($setting['Channel_Report']) > 0) {
                    telegram('sendmessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $porsantreport,
                        'text' => $textreportport,
                        'parse_mode' => "HTML"
                    ]);
                }
                sendmessage($Balance_id['affiliates'], $textadd, null, 'HTML');
            }
        }
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($Balance_id['number_username']) + 1;
            update("user", "number_username", $value, "id", $Balance_id['id']);
            if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
                $value = intval($setting['numbercount']) + 1;
                config_set('setting', "numbercount", $value);
            }
        }
        $balanceformatsell = select("user", "Balance", "id", $get_invoice['id_user'], "select")['Balance'];
        $balanceformatsell = number_format($balanceformatsell, 0);
        $balancebefore = number_format($Balance_id['Balance'], 0);
        $timejalali = jdate('Y/m/d H:i:s');
        $textonebuy = "";
        if ($countinvoice == 1) {
            $textonebuy = $textbotlang['common']['labels']['firstPurchaseAlt'];
        }
        $Response = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $Balance_id['id']],
                ],
            ]
        ]);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['accountCreatedAfterPay'], $textonebuy, $Balance_id['id'], $Balance_id['username'], $username_ac, $get_invoice['Service_location'], $get_invoice['Service_time'], $get_invoice['name_product'], $get_invoice['Volume'], $balancebefore, $balanceformatsell, $get_invoice['id_invoice'], $Balance_id['agent'], $Balance_id['number'], $get_invoice['price_product'], $Payment_report['price'], $timejalali);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $buyreport,
                'text' => $text_report,
                'parse_mode' => "HTML",
                'reply_markup' => $Response
            ]);
        }
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedService'], $username_ac, $get_invoice['Service_location'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart, $Payment_report['dec_not_confirmed']);
            if (!$retry && !isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
    } elseif ($orderType == "extend_user") {
        $balanceformatsell = number_format(select("user", "Balance", "id", $Balance_id['id'], "select")['Balance'], 0);
        $usernamepanel = $service_order['username'];
        $prodcut = $context['product'];
        $extend = $ManagePanel->extend($marzban_list_get['Methodextend'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $nameloc['username'], $prodcut['code_product'], $marzban_list_get['code_panel'], $nameloc);
        if (empty($extend['status'])) {
            return paymentDeliveryPanelFailure($pdo, $Payment_report, $extend);
        }
        $trialName = $textbotlang['common']['labels']['testServiceFn'];
        $trialUpgrade = $nameloc['name_product'] === $trialName
            ? ['name' => $prodcut['name_product'], 'price' => $prodcut['price_product'], 'trial' => $trialName]
            : null;
        if (!settlePaymentDelivery($pdo, $Payment_report, 'fulfilled', $extend, $trialUpgrade)) {
            throw new RuntimeException('Could not complete delivered service change');
        }
        if (!empty($serviceParams['discount_code'])) {
            $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsedFn'], $Balance_id['username'], $Balance_id['id'], $serviceParams['discount_code']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $otherreport,
                    'text' => $text_report,
                ]);
            }
        }
        $keyboardextendfnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backlist'], 'callback_data' => "backorder"],
                ],
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        if ($Balance_id['agent'] == "f") {
            $valurcashbackextend = config_get('shop', "chashbackextend");
        } else {
            $valurcashbackextend = json_decode(config_get('shop', "chashbackextend_agent"), true)[$Balance_id['agent']];
        }
        if (intval($valurcashbackextend) != 0) {
            $result = ($orderPrice * $valurcashbackextend) / 100;
            addBalance($Balance_id['id'], $result);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['extend']['giftChargedFn'], $result), null, 'HTML');
        }
        $priceproductformat = number_format($prodcut['price_product']);
        $textextend = sprintf($textbotlang['users']['extend']['successFn'], $usernamepanel, $prodcut['name_product'], $priceproductformat);
        sendmessage($Balance_id['id'], $textextend, $keyboardextendfnished, 'HTML');
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 2;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $timejalali = jdate('Y/m/d H:i:s');
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['renewedFn'], $Balance_id['id'], $Balance_id['username'], $usernamepanel, $nameloc['Service_location'], $prodcut['name_product'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $priceproductformat, $balanceformatsell, $timejalali);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {

            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedRenew'], $usernamepanel, $prodcut['name_product'], $nameloc['Service_location'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart, $Payment_report['dec_not_confirmed']);
            if (!$retry && !isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
    } elseif ($orderType == "extra_user") {
        $usernamepanel = $service_order['username'];
        $volume = $serviceParams['volume_value'] ?? 0;
        $extra_volume = $ManagePanel->extra_volume($nameloc['username'], $marzban_list_get['code_panel'], $volume, $nameloc);
        if (empty($extra_volume['status'])) {
            return paymentDeliveryPanelFailure($pdo, $Payment_report, $extra_volume);
        }
        if (!settlePaymentDelivery($pdo, $Payment_report, 'fulfilled', $extra_volume)) {
            throw new RuntimeException('Could not complete delivered service change');
        }
        $keyboardextrafnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        $volumesformat = number_format($Payment_report['price'], 0);
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $textvolume = sprintf($textbotlang['users']['extraVolume']['successFn'], $usernamepanel, $volume, $volumesformat);
        sendmessage($Balance_id['id'], $textvolume, $keyboardextrafnished, 'HTML');
        $volumes = $volume;
        if ($Payment_report['Payment_Method'] == "cart to cart") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedExtraVolume'], $volumes, $usernamepanel, $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart);
            if (!$retry && !isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraVolumeFn'], $Balance_id['id'], $volumes, $Payment_report['price'], $usernamepanel, $Balance_id['Balance']);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
    } elseif ($orderType == "extra_time_user") {
        $usernamepanel = $service_order['username'];
        $tmieextra = $serviceParams['day'] ?? 0;
        $extra_time = $ManagePanel->extra_time($nameloc['username'], $marzban_list_get['code_panel'], $tmieextra, $nameloc);
        if (empty($extra_time['status'])) {
            return paymentDeliveryPanelFailure($pdo, $Payment_report, $extra_time);
        }
        if (!settlePaymentDelivery($pdo, $Payment_report, 'fulfilled', $extra_time)) {
            throw new RuntimeException('Could not complete delivered service change');
        }
        $keyboardextrafnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        $volumesformat = number_format($Payment_report['price']);
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $textextratime = sprintf($textbotlang['users']['extraTime']['successFn'], $usernamepanel, $tmieextra, $volumesformat);
        sendmessage($Balance_id['id'], $textextratime, $keyboardextrafnished, 'HTML');
        $volumes = $tmieextra;
        if ($Payment_report['Payment_Method'] == "cart to cart") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedExtraTime'], $volumes, $usernamepanel, $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart);
            if (!$retry && !isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraTimeFn'], $Balance_id['id'], $volumes, $Payment_report['price'], $usernamepanel);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
            ]);
        }
    } else {
        $Payment_report['price'] = number_format($Payment_report['price'], 0);
        $format_price_cart = $Payment_report['price'];
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['newPaymentBalanceFn'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $format_price_cart, $Balance_id['Balance'], $Payment_report['dec_not_confirmed']);
            if (!$retry && !isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        sendmessage($Payment_report['id_user'], sprintf($textbotlang['users']['Balance']['chargedThanks'], $Payment_report['price'], $Payment_report['id_order']), null, 'HTML');
    }
    return true;
}
