<?php
require_once __DIR__.'/loyalty.php';
// All prices are integer toman. Only budgets and activation can change after creation.
function promoSql(PDO $db, string $sql, array $args=[]): PDOStatement
{
    $s=$db->prepare($sql);
    $s->execute($args);
    return $s;
}

function promoLock(PDO $db): string
{
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
}

function promoSetup(PDO $db): void
{
    require_once __DIR__.'/audit_schema.php';
    panelAccessSchema($db);
    $engine=promoLock($db) ? ' ENGINE=InnoDB' : '';
    $db->exec("CREATE TABLE IF NOT EXISTS promotion_orders (
        ref VARCHAR(64) PRIMARY KEY, attempt VARCHAR(80) UNIQUE, campaign VARCHAR(16) NOT NULL, customer VARCHAR(32) NOT NULL,
        created BIGINT NOT NULL, day_key VARCHAR(10) NOT NULL, saving BIGINT NOT NULL, net BIGINT NOT NULL,
        returning_user INT NOT NULL, reactivated INT NOT NULL, state VARCHAR(12) NOT NULL
    )$engine");
    $db->exec("CREATE TABLE IF NOT EXISTS promotion_notices (
        campaign VARCHAR(16) NOT NULL, customer VARCHAR(32) NOT NULL, attempted BIGINT NOT NULL,
        PRIMARY KEY(campaign,customer)
    )$engine");
    $insert=promoLock($db) ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    $db->exec("$insert INTO config(scope,name,value) VALUES ('promotions','rules','{}')");
}

function promoRules(PDO $db,bool $lock=false): array
{
    $json=$db->query("SELECT value FROM config WHERE scope='promotions' AND name='rules'".($lock?promoLock($db):''))->fetchColumn();
    return json_decode($json ?: '{}',true,512,JSON_THROW_ON_ERROR);
}

function promoTime(string $input): int
{
    if ($input==='' || $input==='-') return 0;
    require_once dirname(__DIR__).'/jdf.php';
    $input=strtr($input,array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'),str_split('0123456789')));
    if (!preg_match('~^(14\d\d)/(\d\d)/(\d\d) (\d\d):(\d\d)$~D',$input,$m) || $m[4]>23 || $m[5]>59) throw new InvalidArgumentException('date');
    $start=new DateTimeImmutable(($m[1]+621).'-03-19 '.$m[4].':'.$m[5],new DateTimeZone('Asia/Tehran'));
    $offset=min(6,$m[2]-1)*31+max(0,$m[2]-7)*30+$m[3]-1;
    for ($i=0;$i<=4;$i++) {
        $date=$start->modify(($offset+$i).' days');
        if (gregorian_to_jalali(...array_map('intval',explode('-',$date->format('Y-m-d'))))==array_slice($m,1,3)) return $date->getTimestamp();
    }
    throw new InvalidArgumentException('date');
}

function promoRule(array $in): array
{
    $r=['enabled'=>false];
    foreach (['title'=>48,'product'=>120,'panel'=>120,'customer'=>20] as $key=>$length) {
        $s=trim($in[$key]??'');
        if (mb_strlen($s)>$length || preg_match('/[<>\x00-\x1f]/',$s)) throw new InvalidArgumentException($key);
        $r[$key]=$s;
    }
    if (!$r['title'] || ($r['customer']!=='' && !ctype_digit($r['customer']))) throw new InvalidArgumentException('title/customer');
    foreach (['percent'=>100,'priority'=>999,'minimum'=>100000,'days'=>3650,'cap'=>1000000000000,
        'floor'=>1000000000000,'daily'=>1000000000000,'budget'=>1000000000000,'uses'=>100000] as $key=>$max) {
        $v=(string)($in[$key]??0);
        if (!ctype_digit($v) || $v>$max) throw new InvalidArgumentException($key);
        $r[$key]=(int)$v;
    }
    $r['kind']=$in['kind']??'';
    if ($r['kind']==='first') $r['uses']=1;
    $r['notify']=$r['kind']==='inactive' && ($in['notify']??'')==='1';
    $r['weekdays']=$in['weekdays']??'';
    if (!$r['percent'] || !in_array($r['kind'],['all','first','buy','renew','loyal','inactive'],true)
        || !preg_match('/^[0-6]{0,7}$/D',$r['weekdays']) || ($r['kind']==='inactive' && !$r['days'])
        || ($r['kind']==='loyal' && !$r['minimum'])) throw new InvalidArgumentException('rule');
    foreach (['start','end'] as $key) {
        $r[$key]=$in[$key]??'';
        $r[$key.'At']=promoTime($r[$key]);
    }
    if ($r['endAt'] && $r['startAt'] >= $r['endAt']) throw new InvalidArgumentException('end');
    return $r;
}

function promoChange(PDO $db,string $actor,string $action,array $input): string
{
    promoSetup($db);
    $db->beginTransaction();
    try {
        $rules=promoRules($db,true);
        $id=$input['campaign']??'';
        if ($action==='create') {
            $id=bin2hex(random_bytes(6));
            $rules[$id]=promoRule($input);
        } elseif ($action==='budget' && isset($rules[$id])) {
            $stats=promoStats($db,$id,'',promoDay(time())->format('Y-m-d'));
            $before=$rules[$id];
            foreach (['daily'=>'today','budget'=>'spent'] as $field=>$used) {
                $amount=$input[$field]??null;
                if (!is_string($amount) || !ctype_digit($amount) || $amount>1000000000000
                    || ((int)$amount && $amount<$stats[$used])) throw new InvalidArgumentException('budget');
                $rules[$id][$field]=(int)$amount;
            }
            $detail=$before['daily'].'/'.$before['budget'].' -> '.$rules[$id]['daily'].'/'.$rules[$id]['budget'];
        } elseif (isset($rules[$id]) && in_array($action,['enable','pause'],true)) {
            $rules[$id]['enabled']=$action==='enable';
        } else throw new InvalidArgumentException('campaign');
        promoSql($db,"UPDATE config SET value=? WHERE scope='promotions' AND name='rules'",[json_encode($rules,JSON_THROW_ON_ERROR)]);
        promoSql($db,"INSERT INTO panel_audit(occurred,actor,event_name,outcome,subject,detail,address)
            VALUES (?,?,?,'success',?,?,'')",[time(),$actor,'promotion.'.$action,$id,$detail??$rules[$id]['title']]);
        $db->commit();
        return $id;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

function promoDay(int $now): DateTimeImmutable
{
    return (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Asia/Tehran'));
}

// Checkout and loyalty reporting must agree on rejected and refunded orders.
function promoHistoryFilter(bool $renewal): string
{
    return $renewal ? "s.type='extend_user' AND s.status='paid'
        AND s.price+0>0 AND NOT EXISTS (SELECT 1 FROM payment_report p WHERE p.id_order=s.id_payment
            AND (p.receipt_review IN ('fraud','reversed','pending') OR p.payment_Status IN ('reject','refunded')))
        AND NOT EXISTS (SELECT 1 FROM cancel_service c WHERE c.username=s.username AND c.id_user=s.id_user
            AND LOWER(c.status) NOT IN ('reject','rejected'))" : "i.price_product+0>0 AND LOWER(i.Status) IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold','expired','archivedbyuser','disable','end')
        AND NOT EXISTS (SELECT 1 FROM payment_report p WHERE p.id_order=i.id_payment
            AND (p.receipt_review IN ('fraud','reversed','pending') OR p.payment_Status IN ('reject','refunded')))
        AND NOT EXISTS (SELECT 1 FROM cancel_service c WHERE c.username=i.username AND c.id_user=i.id_user
            AND LOWER(c.status) NOT IN ('reject','rejected'))";
}

function promoHistory(PDO $db,string $uid): array
{
    $row=promoSql($db,"SELECT COUNT(*) AS purchases, MAX(CAST(i.time_sell AS SIGNED)) AS recent
        FROM invoice i WHERE i.id_user=? AND ".promoHistoryFilter(false),[$uid])->fetch(PDO::FETCH_ASSOC);
    $renewals=promoSql($db,"SELECT s.time FROM service_other s WHERE s.id_user=? AND ".promoHistoryFilter(true),[$uid])->fetchAll(PDO::FETCH_COLUMN);
    $recent=(int)$row['recent'];
    foreach ($renewals as $time) $recent=max($recent,ctype_digit($time)?(int)$time:(int)strtotime($time));
    return [(int)$row['purchases']+count($renewals),$recent];
}

function promoStats(PDO $db,string $id,string $uid,string $day): array
{
    return array_map('intval',promoSql($db,"SELECT SUM(saving) spent,
        SUM(CASE WHEN day_key=? THEN saving ELSE 0 END) today,
        SUM(CASE WHEN customer=? THEN 1 ELSE 0 END) uses_count,
        SUM(CASE WHEN state='paid' THEN net ELSE 0 END) revenue,
        SUM(CASE WHEN state='paid' THEN saving ELSE 0 END) granted,
        COUNT(DISTINCT CASE WHEN state='paid' AND returning_user=1 THEN customer END) repeat_count,
        COUNT(DISTINCT CASE WHEN state='paid' AND reactivated=1 THEN customer END) recovered
        FROM promotion_orders WHERE campaign=? AND state IN ('held','paid')",[$day,$uid,$id])->fetch(PDO::FETCH_ASSOC));
}

function promoQuote(PDO $db,array $user,array $product,array $panel,string $type,?array $coupon=null,
    ?string $ref=null,?string $expected=null,?int $now=null,?string $draft=null,?string $message=null): array
{
    $uid=(string)$user['id'];
    if (($product['code_product']??'')==='custom_volume') $product['code_product']='customvolume';
    $base=max(0,(int)round($product['price_product']));
    $now??=time();
    $day=promoDay($now);
    $buy=$type==='buy';
    if ($ref!==null) $db->beginTransaction();
    try {
        // The same row serializes activation, budget checks and reservations.
        $rules=promoRules($db,$ref!==null);
        if ($ref!==null) {
            $user=promoSql($db,'SELECT * FROM user WHERE id=?'.promoLock($db),[$uid])->fetch(PDO::FETCH_ASSOC);
            if (!$user) throw new RuntimeException('Missing customer');
        }
        $rates=['personal'=>(float)($user['pricediscount']??0),'coupon'=>(float)($coupon['price']??0)];
        if (!$buy) {
            $rates['renewal']=(float)($user['agent']==='f' ? config_get('shop','chashbackextend',0)
                : (json_decode(config_get('shop','chashbackextend_agent','{}'),true)[$user['agent']]??0));
        }
        $saving=0;
        $winner='standard';
        $priority=-1;
        $title='';
        foreach ($rates as $key=>$rate) {
            $amount=$base-(int)round($base*(100-max(0,min(100,$rate)))/100);
            if ($amount>$saving) {
                $winner=$key;
                $saving=$amount;
            }
        }
        $history=null;
        $campaign=null;
        foreach ($rules as $id=>$r) {
            if ((!$r['enabled'] && !($ref===null && $draft===(string)$id))
                || $r['startAt']>$now || ($r['endAt'] && $r['endAt']<=$now)
                || ($r['weekdays']!=='' && !str_contains($r['weekdays'],$day->format('w')))
                || ($r['customer']!=='' && $r['customer']!==$uid)
                || ($r['product']!=='' && $r['product']!==(string)$product['code_product'])
                || ($r['panel']!=='' && $r['panel']!==(string)$panel['code_panel'])) continue;
            $history??=promoHistory($db,$uid);
            [$count,$last]=$history;
            $eligible=match($r['kind']) {
                'first'=>$buy && !$count,
                'buy'=>$buy,
                'renew'=>!$buy,
                'loyal'=>$count>=$r['minimum'],
                'inactive'=>$last>0 && $last<=$now-86400*$r['days'],
                'all'=>true,
                default=>false,
            };
            if (!$eligible) continue;
            if ($r['kind']==='first' && promoSql($db,"SELECT 1 FROM promotion_orders WHERE customer=? AND state='paid' LIMIT 1",[$uid])->fetchColumn()) continue;
            $amount=min((int)round($base*$r['percent']/100),$r['cap']?:PHP_INT_MAX,max(0,$base-$r['floor']));
            if (!$amount || $amount<$saving || ($amount===$saving && $r['priority']<=$priority)) continue;
            $stats=promoStats($db,(string)$id,$uid,$day->format('Y-m-d'));
            if (($r['daily'] && $stats['today']+$amount>$r['daily'])
                || ($r['budget'] && $stats['spent']+$amount>$r['budget'])
                || ($r['uses'] && $stats['uses_count']>=$r['uses'])) continue;
            if (in_array($r['kind'],['first','inactive'],true)
                && promoSql($db,"SELECT 1 FROM promotion_orders WHERE customer=? AND state='held' LIMIT 1",[$uid])->fetchColumn()) continue;
            $campaign=(string)$id;
            $winner='campaign';
            $priority=$r['priority'];
            $saving=$amount;
            $title=$r['title'];
        }
        $net=$base-$saving;
        $identity=[$uid,$type,$product['code_product'],$panel['code_panel'],$base,$net,$winner,$campaign,$coupon['codeDiscount']??''];
        $context=$buy ? json_decode((string)($user['Processing_value']??''),true) : null;
        $builder=$product['code_product']==='customvolume' ? ($context['builder']??null) : null;
        if ($builder!==null) {
            $identity[]=[(string)$product['Service_time'],(string)$product['Volume_constraint'],$builder['nonce']];
        }
        $token=substr(hash('sha256',json_encode($identity)),0,16);
        if ($ref!==null) {
            if ($expected!==$token) throw new DomainException('Price changed');
            if ($builder!==null) planClaim($db,$user,$panel,$product,$context,$now);
            if ($campaign!==null) {
                $attempt=$message===null ? null : $uid.':'.$message;
                if ($attempt!==null && promoSql($db,'SELECT 1 FROM promotion_orders WHERE attempt=?',[$attempt])->fetchColumn()) {
                    throw new DomainException('Already processed');
                }
                promoSql($db,"INSERT INTO promotion_orders(ref,attempt,campaign,customer,created,day_key,saving,net,returning_user,reactivated,state)
                    VALUES (?,?,?,?,?,?,?,?,?,?,'held')",[$ref,$attempt,$campaign,$uid,$now,$day->format('Y-m-d'),$saving,$net,
                        (int)($history[0]>0),(int)($rules[$campaign]['kind']==='inactive')]);
            }
            $db->commit();
        }
        return compact('net','saving','winner','campaign','title','token','base');
    } finally {
        if ($ref!==null && $db->inTransaction()) $db->rollBack();
    }
}

function promoFinish(PDO $db,?string $ref,bool $paid): void
{
    if ($ref===null || !promoRules($db)) return;
    promoSql($db,"UPDATE promotion_orders SET state=? WHERE ref=? AND state='held'",[$paid?'paid':'released',$ref]);
}

function promoCaption(array $quote): string
{
    if (!$quote['saving']) return '';
    $label=$quote['title'] ?: ['coupon'=>'کد تخفیف','personal'=>'تخفیف شخصی','renewal'=>'تمدید'][$quote['winner']];
    return "\n🎁 ".htmlspecialchars($label,ENT_QUOTES,'UTF-8').' · '.number_format($quote['saving']).' تومان تخفیف';
}

function promoPreview(PDO $db,array $input): array
{
    $user=promoSql($db,'SELECT * FROM user WHERE id=?',[$input['uid']])->fetch(PDO::FETCH_ASSOC);
    $panel=promoSql($db,'SELECT * FROM marzban_panel WHERE code_panel=?',[$input['server']])->fetch(PDO::FETCH_ASSOC);
    if (!$user || !$panel || !in_array($input['operation'],['buy','renew'],true)) throw new InvalidArgumentException('target');
    $product=promoSql($db,"SELECT * FROM product WHERE code_product=? AND agent=? AND (Location=? OR Location='/all')
        ORDER BY CASE WHEN Location=? THEN 0 ELSE 1 END LIMIT 1",[$input['sku'],$user['agent'],$panel['name_panel'],$panel['name_panel']])->fetch(PDO::FETCH_ASSOC);
    if (!$product) throw new InvalidArgumentException('product');
    return promoQuote($db,$user,$product,$panel,$input['operation'],null,null,null,promoTime($input['at']??'')?:time(),$input['campaign']??null);
}

function promoSummary(PDO $db,string $id,array $r): string
{
    $s=promoStats($db,$id,'',promoDay(time())->format('Y-m-d'));
    $now=time();
    $schedule=($r['endAt'] && $r['endAt']<=$now)?' · پایان یافته':($r['startAt']>$now?' · زمان‌بندی شده':'');
    return ($r['enabled']?'🟢 ':'⏸ ').$r['title'].' · '.$r['percent']."% · ".$r['kind'].$schedule."\n".
        'فروش '.number_format($s['revenue']).' · تخفیف '.number_format($s['granted']).' · رزرو '.number_format($s['spent']-$s['granted']).
        ' · مانده '.($r['budget']?number_format($r['budget']-$s['spent']):'∞').
        ' · بازگشتی '.$s['repeat_count'].' · احیا '.$s['recovered'];
}

function promoResult(array $q): string
{
    return number_format($q['base']).' − '.number_format($q['saving']).' = '.number_format($q['net']).' تومان · '.($q['title']?:$q['winner']);
}

// Run from the existing half-hour cleanup job. A unique claim precedes the
// network call so a retry after a timeout cannot spam the same recipient.
function promoNotices(PDO $db,callable $send,?int $now=null): void
{
    $now??=time();
    $day=promoDay($now);
    $limit=20;
    foreach (promoRules($db) as $id=>$r) {
        if (!$r['enabled'] || !$r['notify'] || $r['kind']!=='inactive'
            || $r['startAt']>$now || ($r['endAt'] && $r['endAt']<=$now)
            || ($r['weekdays']!=='' && !str_contains($r['weekdays'],$day->format('w')))) continue;
        $cursor=promoSql($db,"SELECT value FROM config WHERE scope='promo_cursor' AND name=?",[$id])->fetchColumn()?:'';
        $users=promoSql($db,"SELECT id FROM user WHERE id>? AND LOWER(User_Status)='active'
            AND (?='' OR id=?) ORDER BY id LIMIT 100",[$cursor,$r['customer'],$r['customer']])->fetchAll(PDO::FETCH_COLUMN);
        $last='';
        foreach ($users as $uid) {
            $last=(string)$uid;
            if (!ctype_digit($last) || strlen($last)>20 || promoSql($db,'SELECT 1 FROM promotion_notices WHERE campaign=? AND customer=?',[$id,$uid])->fetchColumn()) continue;
            [, $recent]=promoHistory($db,$last);
            if (!$recent || $recent>$now-86400*$r['days']) continue;
            $s=promoStats($db,(string)$id,$last,$day->format('Y-m-d'));
            if (($r['daily'] && $s['today']>=$r['daily']) || ($r['budget'] && $s['spent']>=$r['budget'])
                || ($r['uses'] && $s['uses_count']>=$r['uses'])) continue;
            $insert=promoLock($db)?'INSERT IGNORE':'INSERT OR IGNORE';
            if (!promoSql($db,"$insert INTO promotion_notices(campaign,customer,attempted) VALUES(?,?,?)",[$id,$uid,$now])->rowCount()) continue;
            $msg='🎁 '.$r['title'].' · تا '.$r['percent'].'٪ تخفیف بازگشت برای سفارش‌های واجد شرایط'.
                ($r['product']!==''?"\nکد محصول ".$r['product']:'').($r['panel']!==''?"\nکد سرور ".$r['panel']:'').
                ($r['endAt']?"\nپایان ".$r['end']:'')."\nمبلغ نهایی را پیش از پرداخت بررسی کنید.";
            $send($last,$msg);
            if (--$limit===0) break;
        }
        promoSql($db,"REPLACE INTO config(scope,name,value) VALUES ('promo_cursor',?,?)",[$id,$limit && count($users)<100?'':$last]);
        if (!$limit) break;
    }
}
