<?php
// Phase 9.1: presentation only. The existing handlers own payment and service actions.
function customerViewLabels(string $lang): array
{
    $keys=['id','joined','role','payments','invited','recent','saved','orders','next','highest','none','plan','used','left','expires','details','refresh','until','discount'];
    return array_combine($keys,match ($lang) {
        'en'=>['Telegram ID','Joined','Account type','Successful payments','Referrals','Recent payments','Campaign savings','Purchases and renewals','Next tier','Highest tier reached','No active loyalty tiers','Plan','Used','Remaining','Expires','Details','Refresh','Orders to go','The best eligible discount applies at checkout.'],
        'ru'=>['ID Telegram','Дата регистрации','Тип аккаунта','Оплачено','Приглашения','Последние платежи','Экономия','Покупки и продления','Следующий уровень','Высший уровень','Нет активных уровней','Тариф','Использовано','Осталось','До','Подробнее','Обновить','Осталось заказов','При оплате применяется лучшая доступная скидка.'],
        'zh'=>['Telegram ID','注册时间','账户类型','已付款笔数','邀请人数','最近付款','累计优惠','购买和续订','下一等级','已达最高等级','暂无会员等级','套餐','已用','剩余','到期日期','详情','刷新','还需订单数','结算时自动应用符合条件的最高折扣。'],
        'ar'=>['معرّف تيليجرام','تاريخ الانضمام','نوع الحساب','المدفوعات الناجحة','الدعوات','آخر المدفوعات','التوفير','المشتريات والتجديدات','المستوى التالي','أعلى مستوى','لا توجد مستويات نشطة','الباقة','المستخدم','المتبقي','الانتهاء','التفاصيل','تحديث','الطلبات المتبقية','يطبق أفضل خصم مستحق عند الدفع.'],
        default=>['شناسه تلگرام','تاریخ عضویت','نوع حساب','پرداخت‌های موفق','دعوت‌ها','پرداخت‌های اخیر','صرفه‌جویی از کمپین‌ها','خرید و تمدید موفق','سطح بعدی','بالاترین سطح','فعلاً سطح فعالی وجود ندارد','طرح','مصرف شده','باقی‌مانده','انقضا','جزئیات','به‌روزرسانی','خرید تا ارتقا','بیشترین تخفیف معتبر هنگام پرداخت اعمال می‌شود.'],
    });
}

function viewHeading(string $title,int $size=2): array
{
    return ['type'=>'heading','size'=>$size,'text'=>trim(strip_tags($title))];
}

function viewTable(array $rows): array
{
    $cell=static fn($value)=>['text'=>trim((string)$value)===''?'—':trim((string)$value),'align'=>'center','valign'=>'middle'];
    return ['type'=>'table','is_compact'=>true,'is_striped'=>true,'cells'=>array_map(
        static fn($row)=>array_map($cell,$row),array_values($rows))];
}

function viewButtons(array $row): array
{
    $buttons=[];
    foreach ($row as $item) {
        $buttons[]=['text'=>trim(strip_tags($item['text']))]+array_intersect_key($item,array_flip(['callback_data','style','url']));
    }
    return ['type'=>'buttons','buttons'=>$buttons];
}

function viewAction(string $text,string $callback): array
{
    return ['text'=>$text,'callback_data'=>$callback];
}

function viewDetails(string $title,string $html): array
{
    $plain=html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
    return ['type'=>'details','summary'=>$title,'blocks'=>[['type'=>'paragraph','text'=>trim($plain)]]];
}

// A rejected edit falls through to the existing text renderer. An unchanged
// message is already visible, so don't replace it with a different layout.
function customerView(string $uid,int $editId,callable $render): bool
{
    try {
        $blocks=$render();
        if (!$blocks) return false;
        $data=['chat_id'=>$uid,'rich_message'=>json_encode(['blocks'=>$blocks],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
        if ($editId>0) $data['message_id']=$editId;
        $response=telegram($editId>0?'editMessageText':'sendRichMessage',$data);
        return !empty($response['ok']) || ($editId>0 && str_contains($response['description']??'','message is not modified'));
    } catch (Throwable $e) {
        error_log('Customer view unavailable, using classic layout');
        return false;
    }
}

function customerClubView(PDO $db,string $uid,array $words,array $l): array
{
    $blocks=[viewHeading('🏆 '.$words[3])];
    $levels=clubLevels(promoRules($db));
    if (!$levels) {
        $blocks[]=['type'=>'paragraph','text'=>$l['none']];
    } else {
        $pos=clubPosition($levels,promoHistory($db,$uid)[0]);
        $saved=promoSql($db,"SELECT SUM(saving) FROM promotion_orders WHERE customer=? AND state='paid'",[$uid])->fetchColumn();
        $rows=[[$pos['tier']['title'],$pos['tier']['percent'].'%'],[$l['orders'],$pos['count']],
            [$l['saved'],number_format((int)$saved).' '.$words[2]]];
        if ($next=$pos['next']) {
            $rows[]=[$l['next'],$next['title'].' · '.$next['percent'].'%'];
            $rows[]=[$l['until'],$pos['left']];
        }
        $blocks[]=viewTable($rows);
        $blocks[]=['type'=>'paragraph','text'=>$next ? viewProgress($pos['progress']) : '🏆 '.$l['highest']];
        $blocks[]=['type'=>'footer','text'=>$l['discount']];
    }
    $blocks[]=viewButtons([viewAction('↻ '.$l['refresh'],'club_status'),viewAction('🏠 '.$words[0],'backuser')]);
    return $blocks;
}

function customerWalletView(PDO $db,string $uid,array $user,array $lang,array $words,array $l): array
{
    $tracking=$lang['users']['orderTracking'];
    $blocks=[viewHeading('💰 '.$words[1]),viewTable([[$words[1],number_format((int)$user['Balance']).' '.$words[2]]]),
        viewButtons([viewAction($lang['textbot']['addBalance'],'Add_Balance'),viewAction($lang['textbot']['discount'],'Discount')])];
    // Match the visibility rules used by the order tracker. No receipt or payment links in the summary.
    $payments=promoSql($db,"SELECT id,time,price,fee_amount,gross_amount,payment_Status FROM payment_report
        WHERE id_user=? AND COALESCE(bottype,'')='' AND COALESCE(Payment_Method,'') NOT IN ('','add balance by admin','low balance by admin')
        ORDER BY id DESC LIMIT 3",[$uid])->fetchAll(PDO::FETCH_ASSOC);
    $blocks[]=viewHeading($l['recent'],4);
    if (!$payments) $blocks[]=['type'=>'paragraph','text'=>$tracking['empty']];
    foreach ($payments as $p) {
        $state=match (strtolower((string)$p['payment_Status'])) {
            'paid'=>'approved','unpaid'=>'awaiting','waiting'=>'receiptReview','expire'=>'expired','reject'=>'rejected',default=>'unknown',
        };
        $amount=recordedPaymentAmount($p['price'],$p['fee_amount'],$p['gross_amount']);
        $date=substr((string)$p['time'],0,10);
        $label=number_format($amount).' '.$words[2].' · '.$tracking[$state];
        $blocks[]=viewButtons([viewAction($date!==''?$date.' · '.$label:$label,'trackpay:'.$p['id'])]);
    }
    $blocks[]=viewButtons([viewAction($tracking['button'],'trackorders:1'),viewAction('↻ '.$l['refresh'],'dash:wallet')]);
    $blocks[]=viewButtons([viewAction($words[5],'account'),viewAction('🏠 '.$words[0],'backuser')]);
    return $blocks;
}

function customerAccountView(array $user,array $lang,array $words,array $l,string $role,string $joined,int $paid,string $details,bool $services): array
{
    $rows=[[$l['id'],$user['id']],[$l['role'],$role],[$l['joined'],$joined],
        [$words[1],number_format((int)$user['Balance']).' '.$words[2]],[$l['payments'],$paid],[$l['invited'],(int)$user['affiliatescount']]];
    $links=[viewAction('💰 '.$words[1],'dash:wallet')];
    if ($services) $links[]=viewAction($lang['textbot']['purchasedServices'],'services:all:1');
    return [viewHeading('👤 '.$words[5]),viewTable($rows),viewDetails($l['details'],$details),viewButtons($links),
        viewButtons([viewAction('🏆 '.$words[3],'club_status'),viewAction($lang['users']['orderTracking']['button'],'trackorders:1')]),
        viewButtons([viewAction($lang['language']['changeButton'],'ّchange_language'),viewAction('🏠 '.$words[0],'backuser')])];
}

function customerServiceListView(array $lang,array $rows,string $filter,int $total,int $page,int $last): array
{
    $labels=$lang['users']['serviceList'];
    $blocks=[viewHeading($lang['textbot']['purchasedServices']),viewTable([[$labels[$filter],$total]])];
    if (!$total) $blocks[]=['type'=>'paragraph','text'=>$labels['empty']];
    elseif ($last>1) $blocks[]=['type'=>'paragraph','text'=>sprintf($labels['page'],$page,$last)];
    foreach ($rows as $row) $blocks[]=viewButtons($row);
    return $blocks;
}

function viewProgress(float $percent): string
{
    $percent=min(100,max(0,$percent));
    $filled=(int)floor($percent/10);
    return str_repeat('▰',$filled).str_repeat('▱',10-$filled).' '.$percent.'%';
}

function customerServiceView(array $l,string $username,string $status,string $plan,string $used,string $left,
    string $expires,string $details,string $keyboard,?float $remainingPercent=null): array
{
    $blocks=[viewHeading($username),['type'=>'paragraph','text'=>strip_tags($status)],
        viewTable([[$l['plan'],$plan],[$l['used'],$used],[$l['left'],$left],[$l['expires'],$expires]])];
    if ($remainingPercent!==null) {
        $blocks[]=['type'=>'paragraph','text'=>$l['left'].' · '.viewProgress($remainingPercent)];
    }
    $blocks[]=viewDetails($l['details'],$details);
    foreach (json_decode($keyboard,true,512,JSON_THROW_ON_ERROR)['inline_keyboard'] as $row) {
        if ($row) $blocks[]=viewButtons($row);
    }
    return $blocks;
}
