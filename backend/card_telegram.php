<?php
// Telegram handlers are reached only from the private administrator branch.
function cardLabels(bool $fa): array
{
    $pairs = [
        'title'=>['تأیید خودکار کارت به کارت','Card receipt approval'],
        'warning'=>['پرداخت بانکی بررسی نمی‌شود. پس از تأیید خودکار، رسید را با گردش حساب تطبیق دهید.','Timed approval does not check the bank. Compare each receipt with your statement.'],
        'off'=>['خاموش','Off'], 'all'=>['برای همه','Everyone'],
        'returning'=>['برای همه به جز خرید اول','Except first purchase'],
        'minimum'=>['حداقل خرید تأییدشده','Minimum verified purchases'],
        'maximum'=>['سقف مبلغ با کارمزد (۰ بدون سقف)','Maximum including fees (0 unlimited)'],
        'minutes'=>['زمان انتظار (دقیقه)','Delay in minutes'],
        'daily'=>['سقف هر کاربر در ۲۴ ساعت','Per customer in 24 hours'],
        'pending'=>['در انتظار بررسی','Pending review'],
        'limit'=>['سقف بررسی‌نشده هر کاربر','Unreviewed per customer'],
        'verified'=>['تأیید شده','Verified'], 'fraud'=>['رسید جعلی','Fraudulent'],
        'verify'=>['تأیید نهایی','Verify receipt'], 'block'=>['مسدودسازی کاربر','Block customer'],
        'suspend'=>['تعلیق سرویس مرتبط','Suspend linked service'],
        'reverse'=>['برگشت اعتبار کیف پول','Reverse wallet credit'],
        'history'=>['سابقه پرداخت‌ها','Payment history'], 'next'=>['بعدی','Next'],
        'back'=>['بازگشت','Back'], 'menu'=>['تنظیمات رسید','Receipt settings'],
        'confirm'=>['تأیید عملیات','Confirm action'], 'saved'=>['انجام شد','Saved'],
        'empty'=>['رسیدی نیست','No receipts'], 'photo'=>['تصویر رسید','Receipt image'],
        'failed'=>['انجام نشد. وضعیت رسید، تحویل و موجودی را بررسی کنید.','Not completed. Check review status, delivery and available balance.'],
        'customer'=>['کاربر','Customer'], 'amount'=>['مبلغ','Amount'],
        'count'=>['خرید تأییدشده','Verified purchases'], 'save'=>['ذخیره تنظیمات','Save settings'],
        'exceptions'=>['استثناها و فهرست مجاز','Exceptions and allowlist'],
        'manual'=>['رسید ردشده نیاز به بررسی دستی دارد. رسید جعلی مانع تأیید خودکار بعدی می‌شود.','A rejection requires manual review. Fraud disables future automatic approval.'],
        'input'=>['عدد وارد کنید','Enter a number'], 'credit'=>['اعتبار ثبت شده','Recorded wallet credit'],
    ];
    return cardRiskLabels($fa) + array_map(static fn($v)=>$v[$fa ? 0 : 1],$pairs);
}

function cardButton(string $title, string $action): array
{
    return ['text'=>$title,'callback_data'=>'cr:' . $action];
}

function cardTelegramMenu(string $admin): void
{
    global $user;
    $l = cardLabels(($user['lang'] ?? 'fa') === 'fa');
    $policy = cardPolicy();
    $rows = [];
    foreach (['off','all','returning'] as $mode) {
        $rows[] = [cardButton(($policy['mode'] === $mode ? '✅ ' : '') . $l[$mode], 'mode:' . $mode)];
    }
    foreach (['minutes','minimum','maximum','daily','pending'] as $key) {
        $rows[] = [cardButton($l[$key === 'pending' ? 'limit' : $key] . ' · ' . $policy[$key], 'set:' . $key)];
    }
    $rows[] = [cardButton($l['limits'],'limits'),cardButton($l['checks'],'checks')];
    $rows[] = [cardButton($l['held'],'list:held:0'),cardButton($l['flagged'],'list:flagged:0')];
    $rows[] = [cardButton($l['report'],'report'),cardButton($l['restricted'],'restricted:0')];
    $rows[] = [['text'=>$l['exceptions'],'callback_data'=>'paygwopt-excludeUserAutoConfirm']];
    $rows[] = [cardButton($l['pending'],'list:pending:0'),cardButton($l['fraud'],'list:fraud:0')];
    $rows[] = [cardButton($l['verified'],'list:verified:0'),['text'=>$l['back'],'callback_data'=>'paygwlist']];
    sendmessage($admin, $l['title'] . "\n" . $l['warning'] . "\n" . $l['manual'], json_encode(['inline_keyboard'=>$rows]), null);
}

function cardSummary(PDO $db, array $p, array $l): string
{
    $count = cardVerifiedCount($db,(string)$p['id_user']);
    $tier = cardRestricted($db,(string)$p['id_user']) ? 'restricted' : cardTier($count,cardPolicy());
    $held = $p['receipt_origin']==='hold';
    $text = $l['title'] . ' #' . $p['id'] . ' · ' . $l[$held ? 'held' : $p['receipt_review']]
        . "\n" . $l['customer'] . ' ' . $p['id_user'] . ' · ' . $l['amount'] . ' ' . number_format(cardAmount($p))
        . "\n" . $l['tier'] . ' ' . ($l[$tier.'_tier'] ?? $l[$tier]) . ' · ' . $l['count'] . ' ' . $count
        . "\n" . ($l[cardKind($p) ?? 'category']) . ' · ' . $l['credit'] . ' ' . number_format($p['receipt_credit']);
    if ($held) {
        $text .= "\n" . $p['at_updated'] . "\n" . $l['manual_hint'];
        if (!empty($p['receipt_risk'])) $text .= "\n⚠ " . ($l[$p['receipt_risk']] ?? $l['flagged']);
    } else {
        $text .= "\n" . $l['minutes'] . ' ' . (int)(($p['receipt_auto_at'] - strtotime($p['at_updated'])) / 60)
            . "\n" . date('Y-m-d H:i:s', $p['receipt_auto_at']) . ' · ' . $p['fulfillment_status'];
    }
    $scan = json_decode((string)($p['receipt_scan'] ?? ''),true);
    if (isset($scan['last4']) || isset($scan['amount']) || isset($scan['date'])) $text .= "\nOCR · " . ($scan['date'] ?? '—') . ' · ' . ($scan['amount'] ?? '—') . ' · …' . ($scan['last4'] ?? '—');
    return $text;
}

function cardSendReview(PDO $db, string $admin, array $p, array $l): void
{
    $rows = [];
    foreach (cardActions($p) as $action) $rows[] = [cardButton($l[$action], 'ask:' . $action . ':' . $p['id'])];
    $rows[] = [cardButton($l['history'],'history:' . $p['id']),cardButton($l['menu'],'menu')];
    $msg = cardSummary($db,$p,$l);
    $keys = json_encode(['inline_keyboard'=>$rows]);
    $sent = telegram('sendPhoto',['chat_id'=>$admin,'photo'=>$p['receipt_file_id'],'caption'=>$msg,'reply_markup'=>$keys]);
    if (empty($sent['ok'])) sendmessage($admin, $msg, $keys, null);
}

function cardNotify(PDO $db, int $id, string $owner, string $chat, $topic): void
{
    $p = cardViewReceipt($db,$id);
    if (!$p) return;
    $lang = cardQuery($db,'SELECT lang FROM user WHERE id=?',[$owner])->fetchColumn();
    $l = cardLabels(!$lang || $lang === 'fa');
    if ($owner !== '') cardSendReview($db,$owner,$p,$l);
    if (!isTelegramChatIdEmpty($chat) && $chat !== $owner) {
        unset($p['receipt_scan']);
        telegram('sendmessage',['chat_id'=>$chat,'message_thread_id'=>$topic,'text'=>cardSummary($db,$p,$l)]);
    }
}

function cardTelegramHandle(PDO $db, string $admin, string $data, string $text, string $step): void
{
    global $callback_query_id, $user;
    $l = cardLabels(($user['lang'] ?? 'fa') === 'fa');
    $actor = 'tg:' . $admin;
    $reply = static function(string $body, array $rows = []) use ($admin,$l) {
        $rows[] = [cardButton($l['menu'],'menu')];
        sendmessage($admin,$body,json_encode(['inline_keyboard'=>$rows]),null);
    };
    if ($data !== '') telegram('answerCallbackQuery',['callback_query_id'=>$callback_query_id]);
    step('home',$admin);
    $fields = cardRiskFields();
    if ($data==='cr:report') {
        $reply(cardReport($db,$l));
        return;
    }
    if (preg_match('/^cr:restricted:(\d{1,8})$/D',$data,$m)) {
        $ids = cardRestrictedList($db,(int)$m[1]);
        $rows = count($ids)>10 ? [[cardButton($l['next'],'restricted:'.((int)$m[1]+10))]] : [];
        $reply($l['restricted']."\n".($ids ? implode("\n",array_slice($ids,0,10)) : $l['empty']),$rows);
        return;
    }
    if (in_array($data,['cr:limits','cr:checks'],true)) {
        $policy = cardPolicy();
        $rows = [];
        foreach ($fields as $key=>[$default,$min,$max]) {
            if (in_array($key,['regular','trusted','new_cap','basic_cap','regular_cap','trusted_cap','day_amount','exposure'],true) !== ($data==='cr:limits')) continue;
            $value = $max===1 ? $l[$policy[$key] ? 'on':'off'] : number_format($policy[$key]);
            $rows[] = [cardButton($l[$key].' · '.$value,'set:'.$key)];
        }
        $reply($l['units']."\n".$l['ocr_note']."\n".$l['switch_hint'],$rows);
        return;
    }
    if (preg_match('/^cr:mode:(all|off|returning)$/D',$data,$m)) {
        if (!cardSavePolicy($db,['mode'=>$m[1]] + cardPolicy(),$actor)) $reply($l['failed']);
    } elseif (preg_match('/^cr:set:([a-z_]+)$/D',$data,$m) && isset(cardPolicy()[$m[1]]) && $m[1]!=='mode') {
        step('cr_input_' . $m[1],$admin);
        $reply($l[$m[1] === 'pending' ? 'limit' : $m[1]] . "\n" . $l['input'] . (isset($fields[$m[1]]) ? ' ('.$fields[$m[1]][1].'–'.$fields[$m[1]][2].')' : ''));
        return;
    } elseif ($data === '' && preg_match('/^cr_input_([a-z_]+)$/D',$step,$m) && isset(cardPolicy()[$m[1]]) && $m[1]!=='mode') {
        $ok = cardSavePolicy($db,[$m[1]=>convertPersianNumbersToEnglish(trim($text))] + cardPolicy(),$actor);
        $reply($l[$ok ? 'saved':'failed']);
        return;
    } elseif (preg_match('/^cr:list:(pending|verified|fraud|held|flagged):(\d{1,8})$/D',$data,$m)) {
        $offset = (int)$m[2];
        $payments = cardQueue($db,$m[1],$offset);
        $rows = [];
        foreach (array_slice($payments,0,5) as $p) {
            $rows[] = [cardButton('#' . $p['id'] . ' · ' . $p['id_user'] . ' · ' . number_format(cardAmount($p)), 'show:' . $p['id'])];
        }
        if (count($payments)>5) $rows[] = [cardButton($l['next'],'list:' . $m[1] . ':' . ($offset+5))];
        $reply($l[$payments ? $m[1] : 'empty'],$rows);
        return;
    } elseif (preg_match('/^cr:(show|history|ask:(?:verify|fraud|reverse|block|suspend)|do:(?:verify|fraud|reverse|block|suspend)):(\d+)$/D',$data,$m)) {
        $id = (int)$m[2];
        $p = cardViewReceipt($db,$id);
        if (!$p) { $reply($l['failed']); return; }
        if ($m[1] === 'history') {
            $lines = [$l['history'] . ' · ' . $p['id_user']];
            foreach (cardHistory($db,$p['id_user']) as $row) $lines[] = $row;
            $reply(implode("\n",$lines),[[cardButton($l['back'],'show:' . $id)]]);
            return;
        }
        if ($m[1] !== 'show') {
            [$verb,$action] = explode(':',$m[1]);
            if (!in_array($action,cardActions($p),true)) { $reply($l['failed']); return; }
            if ($verb === 'ask') {
                $reply(cardSummary($db,$p,$l) . "\n" . $l[$action] . '?',[
                    [cardButton($l['confirm'],'do:' . $action . ':' . $id),cardButton($l['back'],'show:' . $id)]]);
                return;
            }
            $ok = cardReview($db,$id,$action,$actor,'cardSuspendInvoice');
            $reply($l[$ok ? 'saved':'failed']);
            $p = cardReceipt($db,$id);
        }
        cardSendReview($db,$admin,$p,$l);
        return;
    }
    cardTelegramMenu($admin);
}

function cardHistory(PDO $db, string $uid): array
{
    $lines = [];
    foreach (cardQuery($db, 'SELECT id,price,Payment_Method,payment_Status,receipt_review,fulfillment_status
        FROM payment_report WHERE id_user=? ORDER BY id DESC LIMIT 10',[$uid]) as $r) {
        $lines[] = '#' . $r['id'] . ' · ' . number_format((int)$r['price']) . ' · ' . $r['Payment_Method']
            . ' · ' . $r['payment_Status'] . ' ' . $r['fulfillment_status'] . ' ' . $r['receipt_review'];
    }
    return $lines;
}
