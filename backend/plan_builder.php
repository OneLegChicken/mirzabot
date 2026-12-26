<?php
// Single-service custom purchases only. Prices are always calculated from the
// agent's current server settings. Telegram receives no purchase authority.
function planLimits(array $panel,array $user,bool $noProducts): array
{
    $agent=$user['agent'];
    $hidden=json_decode($panel['hide_user']??'[]',true);
    if ($panel['status']!=='active' || $panel['type']==='Manualsale'
        || !in_array($panel['agent'],['all',$agent],true)
        || (is_array($hidden) && in_array($user['id'],$hidden))
        || (!$noProducts && (json_decode($panel['customvolume']??'[]',true)[$agent]??0)!=1)) {
        throw new DomainException('Panel unavailable');
    }
    $values=[];
    foreach (['maintime','maxtime','mainvolume','maxvolume','pricecustomtime','pricecustomvolume'] as $name) {
        $raw=json_decode($panel[$name]??'[]',true)[$agent]??null;
        $value=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($value===false || $raw===null) throw new DomainException('Invalid limits');
        $values[]=$value;
    }
    [$minDays,$maxDays,$minGb,$maxGb,$dayRate,$gbRate]=$values;
    if ($minDays>$maxDays || $minGb>$maxGb || !is_int($maxDays*$dayRate+$maxGb*$gbRate)) {
        throw new DomainException('Invalid price range');
    }
    return compact('minDays','maxDays','minGb','maxGb','dayRate','gbRate');
}

function planAvailability(PDO $db,array $panel,array $user): array
{
    $limits=planLimits($panel,$user,!$db->query('SELECT 1 FROM product LIMIT 1')->fetchColumn());
    if (is_numeric($panel['limit_panel']??null)) {
        $count=promoSql($db,"SELECT COUNT(*) FROM invoice WHERE Service_location=? AND ".customerServiceFilterCondition('all'),
            [$panel['name_panel']])->fetchColumn();
        if ((int)$count>=(int)$panel['limit_panel']) throw new DomainException('Capacity reached');
    }
    return $limits;
}

function planQuote(PDO $db,array $user,array $panel,array $limits,int $days,int $gb): array
{
    if ($days<$limits['minDays'] || $days>$limits['maxDays'] || $gb<$limits['minGb'] || $gb>$limits['maxGb']) {
        throw new DomainException('Outside limits');
    }
    return promoQuote($db,$user,[
        'code_product'=>'customvolume','Service_time'=>$days,'Volume_constraint'=>$gb,
        'price_product'=>$days*$limits['dayRate']+$gb*$limits['gbRate'],
    ],$panel,'buy');
}

function planLabels(string $lang): array
{
    return match ($lang) {
        'en'=>['Build a subscription','Server','Days','GB','Base price','Discount','Total','Wallet','Shortfall','Review invoice','Enter manually','Price updated. Review the new total.','Unlimited','Refresh','This plan is unavailable. Please choose another server.'],
        'ru'=>['Настройка подписки','Сервер','Дни','ГБ','Стоимость','Скидка','Итого','Баланс','К доплате','Проверить заказ','Ввести вручную','Цена изменилась. Проверьте сумму.','Безлимит','Обновить','Тариф недоступен. Выберите другой сервер.'],
        'zh'=>['自定义订阅','服务器','天数','GB','原价','优惠','合计','钱包','需补付','核对订单','手动输入','价格已更新，请核对。','不限','刷新','此套餐不可用，请选择其他服务器。'],
        default=>['ساخت اشتراک','سرور','روز','گیگابایت','قیمت اولیه','تخفیف','مبلغ نهایی','موجودی کیف پول','کسری موجودی','بررسی و ادامه خرید','ورود دستی','قیمت تغییر کرد. مبلغ جدید را بررسی کنید.','نامحدود','به‌روزرسانی','این طرح در دسترس نیست. لطفاً سرور دیگری انتخاب کنید.'],
    };
}

// The same allowlist drives the keyboard and validates every requested change.
function planChoices(string $axis,int $current,int $min,int $max): array
{
    $values=$axis==='d'?[1,7,15,30,60,90,180,365]:[1,5,10,20,30,40,50,100,200,500,1000,3000];
    $presets=array_unique([$min,...$values,$max]);
    sort($presets,SORT_NUMERIC);
    $out=[];
    foreach ($presets as $v) if ($v>=$min && $v<=$max) $out[$axis.$v]=$v;
    foreach ([-10,-1,1,10] as $delta) {
        $v=$current+$delta;
        $out[$axis.sprintf('%+d',$delta)]=is_int($v) && $v>=$min && $v<=$max ? $v : null;
    }
    return $out;
}

function planAdjust(array $state,array $limits,string $action): array
{
    if (in_array($action,['review','refresh','manual'],true)) return $state;
    $axis=$action[0]??'';
    $field=match ($axis) { 'd'=>'Days','g'=>'Gb',default=>throw new DomainException('Invalid control') };
    $choices=planChoices($axis,$state[$axis],$limits['min'.$field],$limits['max'.$field]);
    if (!isset($choices[$action]) || $choices[$action]===$state[$axis]) throw new DomainException('Invalid selection');
    $state[$axis]=$choices[$action];
    return $state;
}

function planBlocks(array $state,array $limits,array $quote,array $user,string $back,bool $changed=false): array
{
    $l=planLabels($user['lang']??'fa');
    $unit=dashboardLabels($user['lang']??'fa')[2];
    $money=static fn($amount)=>number_format($amount).' '.$unit;
    $action=static fn($text,$op)=>viewAction($text,'plan:'.$state['nonce'].':'.$op);
    $value=static fn($v,$label)=>$v===0?$l[12]:number_format($v).' '.$label;
    $blocks=[viewHeading('🛒 '.$l[0]),viewTable([
        [$l[1],$state['panel']],[$l[2],$value($state['d'],$l[2])],[$l[3],$value($state['g'],$l[3])],
    ])];
    foreach (['d'=>['Days',2,'dayRate'],'g'=>['Gb',3,'gbRate']] as $axis=>[$field,$label,$rate]) {
        $blocks[]=viewHeading($l[$label].' · '.$money($limits[$rate]),4);
        $presets=$steps=[];
        foreach (planChoices($axis,$state[$axis],$limits['min'.$field],$limits['max'.$field]) as $op=>$v) {
            $step=in_array($op[1],['+','-'],true);
            $selected=$v===$state[$axis];
            $caption=$step?substr($op,1):$value($v,$l[$label]);
            $button=$selected || $v===null ? ['text'=>($selected?'✓ ':'').$caption,'disabled'=>(object)[]] : $action($caption,$op);
            if ($selected) $button['style']='success';
            if ($step) $steps[]=$button;
            else $presets[]=$button;
        }
        foreach (array_chunk($presets,3) as $row) $blocks[]=['type'=>'buttons','buttons'=>$row];
        $blocks[]=['type'=>'buttons','buttons'=>$steps];
    }
    $discount=$l[5].(!empty($quote['title'])?' · '.$quote['title']:'');
    $balance=(int)$user['Balance'];
    $rows=[[$l[4],$money($quote['base'])],[$discount,$money($quote['saving'])],[$l[6],$money($quote['net'])],
        [$l[7],$money($balance)]];
    if ($user['agent']!=='n2' && $quote['net']>0) $rows[]=[$l[8],$money(max(0,$quote['net']-$balance))];
    $blocks[]=viewTable($rows);
    if ($changed) $blocks[]=['type'=>'paragraph','text'=>'⚠️ '.$l[11]];
    $blocks[]=viewButtons([$action('🧾 '.$l[9],'review')+['style'=>'success']]);
    $blocks[]=viewButtons([$action('↻ '.$l[13],'refresh'),$action($l[10],'manual')]);
    $blocks[]=viewButtons([$action($back,'back')]);
    return $blocks;
}

function planOpen(PDO $db,array $user,array $panel,string $back): bool
{
    try {
        $limits=planAvailability($db,$panel,$user);
        $state=['panel'=>$panel['name_panel'],'code'=>(string)$panel['code_panel'],'agent'=>$user['agent'],
            'd'=>$limits['minDays'],'g'=>$limits['minGb'],'expires'=>time()+900,'nonce'=>bin2hex(random_bytes(10))];
        $quote=planQuote($db,$user,$panel,$limits,$state['d'],$state['g']);
        $state['quote']=$quote['token'];
        $response=telegram('sendRichMessage',['chat_id'=>$user['id'],'rich_message'=>json_encode([
            'blocks'=>planBlocks($state,$limits,$quote,$user,$back),
        ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        if (empty($response['ok']) || empty($response['result']['message_id'])) return false;
        $state['message']=(int)$response['result']['message_id'];
        promoSql($db,"UPDATE user SET step='plan_builder',Processing_value_one=? WHERE id=?",
            [json_encode($state,JSON_THROW_ON_ERROR),$user['id']]);
        clearSelectCache('user');
        return true;
    } catch (DomainException $e) {
        // An unavailable panel must not be bypassed by falling back to manual entry.
        sendmessage($user['id'],planLabels($user['lang']??'fa')[14],
            json_encode(['inline_keyboard'=>[[viewAction($back,'backuser')]]]),null);
        return true;
    } catch (Throwable $e) {
        error_log('Plan builder unavailable, using text entry');
        return false;
    }
}

function planRead(array $user,int $message,string $data,int $now): array
{
    $state=json_decode((string)$user['Processing_value_one'],true);
    $context=json_decode((string)$user['Processing_value'],true);
    if ($user['step']!=='plan_builder' || !is_array($state)
        || !preg_match('/^plan:([a-f0-9]{20}):([a-z0-9+-]{1,22})$/D',$data,$m)
        || ($state['nonce']??null)!==$m[1] || ($state['message']??null)!==$message
        || ($state['expires']??0)<=$now || $state['agent']!==$user['agent']
        || ($context['name_panel']??null)!==$state['panel']) throw new DomainException('Expired control');
    return [$state,$m[2],$context];
}

// The webhook holds the per-customer lock. Consume a revision only once,
// even when Telegram retries a callback or two taps arrive together.
function planSave(PDO $db,array $user,string $step,string $value,string $context): void
{
    $changed=promoSql($db,"UPDATE user SET step=?,Processing_value_one=?,Processing_value=?
        WHERE id=? AND step='plan_builder' AND Processing_value_one=? AND Processing_value=?",
        [$step,$value,$context,$user['id'],$user['Processing_value_one'],$user['Processing_value']]);
    if (!$changed->rowCount()) throw new DomainException('Stale plan');
    clearSelectCache('user');
}

function planHandle(PDO $db,array &$user,int $message,string $data,string $back): ?string
{
    [$state,$op,$context]=planRead($user,$message,$data,time());
    if ($op==='back') {
        planSave($db,$user,'home','0',$user['Processing_value']);
        return 'back';
    }
    $panel=promoSql($db,'SELECT * FROM marzban_panel WHERE name_panel=? AND code_panel=?',
        [$state['panel'],$state['code']])->fetch(PDO::FETCH_ASSOC);
    if (!$panel) throw new DomainException('Panel missing');
    $limits=planAvailability($db,$panel,$user);
    $state=planAdjust($state,$limits,$op);
    $quote=planQuote($db,$user,$panel,$limits,$state['d'],$state['g']);
    $changed=$op==='review' && $quote['token']!==$state['quote'];
    if ($op==='review' && !$changed) {
        $step=in_array(usernameMethodKey($panel['MethodUsername']),['customUsername','customUsernameRandom'],true)
            ? 'getvolumecustomusername' : 'getvolumecustomuser';
        $context['builder']=['sku'=>'customvolume_'.$state['d'].'_'.$state['g'],'nonce'=>$state['nonce'],'expires'=>$state['expires'],'agent'=>$state['agent'],'code'=>$state['code']];
        $raw=json_encode($context,JSON_THROW_ON_ERROR);
        planSave($db,$user,$step,(string)$state['g'],$raw);
        $user['Processing_value']=$raw;
        $user['Processing_value_one']=(string)$state['g'];
        $user['step']=$step;
        return (string)$state['d'];
    }
    $state['nonce']=bin2hex(random_bytes(10));
    $state['quote']=$quote['token'];
    if ($op==='manual' || !customerView((string)$user['id'],$message,
        fn()=>planBlocks($state,$limits,$quote,$user,$back,$changed))) {
        planSave($db,$user,'home','0',$user['Processing_value']);
        $user['step']='home';
        return 'manual';
    }
    planSave($db,$user,'plan_builder',json_encode($state,JSON_THROW_ON_ERROR),$user['Processing_value']);
    return null;
}

// Called inside promoQuote's transaction after locking the customer's row.
// A claim rolls back together with a failed promotion reservation.
function planClaim(PDO $db,array $user,array $panel,array $product,array $context,int $now): void
{
    $session=$context['builder'];
    $sku='customvolume_'.$product['Service_time'].'_'.$product['Volume_constraint'];
    if (!$db->inTransaction() || $user['step']!=='payment' || $user['Processing_value_one']!==$sku
        || !empty($session['claimed']) || $session['expires']<=$now || $session['agent']!==$user['agent']
        || $session['sku']!==$sku || $session['code']!==(string)$panel['code_panel']) {
        throw new DomainException('Expired invoice');
    }
    $fresh=promoSql($db,'SELECT * FROM marzban_panel WHERE name_panel=? AND code_panel=?'.promoLock($db),
        [$context['name_panel'],$session['code']])->fetch(PDO::FETCH_ASSOC);
    if (!$fresh) throw new DomainException('Panel unavailable');
    $limits=planAvailability($db,$fresh,$user);
    $days=(int)$product['Service_time'];
    $gb=(int)$product['Volume_constraint'];
    if ($days<$limits['minDays'] || $days>$limits['maxDays'] || $gb<$limits['minGb'] || $gb>$limits['maxGb']
        || $days*$limits['dayRate']+$gb*$limits['gbRate']!==(int)$product['price_product']) {
        throw new DomainException('Terms changed');
    }
    $context['builder']['claimed']=true;
    $result=promoSql($db,'UPDATE user SET Processing_value=? WHERE id=? AND Processing_value=?',
        [json_encode($context,JSON_THROW_ON_ERROR),$user['id'],$user['Processing_value']]);
    if (!$result->rowCount()) throw new DomainException('Already confirmed');
}
