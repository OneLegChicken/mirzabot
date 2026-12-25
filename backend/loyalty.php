<?php
// Only standing, store-wide offers define membership. Targeted promotions
// still participate in checkout without making promises to unrelated users.
function clubLevels(array $rules): array
{
    $levels=[];
    foreach ($rules as $id=>$rule) {
        if (!$rule['enabled'] || $rule['kind']!=='loyal' || $rule['product']!=='' || $rule['panel']!==''
            || $rule['customer']!=='' || $rule['weekdays']!=='' || $rule['startAt'] || $rule['endAt']) continue;
        $levels[]=['id'=>(string)$id]+$rule;
    }
    usort($levels,static fn($a,$b)=>[$a['minimum'],-$a['percent'],-$a['priority']]<=>[$b['minimum'],-$b['percent'],-$b['priority']]);
    $best=0;
    $out=[];
    foreach ($levels as $r) {
        if ($r['percent']<=$best) continue;
        $out[]=$r;
        $best=$r['percent'];
    }
    return $out;
}

function clubPosition(array $levels,int $count): array
{
    $tier=['title'=>'Standard','minimum'=>0,'percent'=>0,'id'=>'base'];
    $next=null;
    foreach ($levels as $level) {
        if ($level['minimum']>$count) { $next=$level; break; }
        $tier=$level;
    }
    $left=$next ? $next['minimum']-$count : 0;
    $progress=$next ? (int)floor(100*$count/$next['minimum']) : 100;
    return compact('tier','next','count','left','progress');
}

function clubCard(PDO $db,string $uid): string
{
    $levels=clubLevels(promoRules($db));
    if (!$levels) return 'باشگاه مشتریان در حال حاضر سطح فعالی ندارد.';
    $pos=clubPosition($levels,promoHistory($db,$uid)[0]);
    $saved=(int)promoSql($db,"SELECT SUM(saving) FROM promotion_orders WHERE customer=? AND state='paid'",[$uid])->fetchColumn();
    $filled=intdiv($pos['progress'],10);
    $tier=$pos['tier'];
    $next=$pos['next'];
    return "🏆 باشگاه مشتریان\n".$tier['title'].' · '.$tier['percent']."٪\nخرید و تمدید موفق · ".$pos['count'].
        "\nصرفه‌جویی از کمپین‌ها · ".number_format($saved)." تومان\n".
        ($next ? "تا ".$next['title']." (".$next['percent']."٪) · ".$pos['left']." خرید دیگر" : 'بالاترین سطح').
        "\n".str_repeat('▰',$filled).str_repeat('▱',10-$filled).' '.$pos['progress']."٪\n".
        'بیشترین تخفیف معتبر هنگام پرداخت اعمال می‌شود.';
}

// Two history queries per batch instead of per customer. The estimate replays
// current rates against recorded prices, without changing historical orders.
function clubHistoryBatch(PDO $db,array $ids,int $since): array
{
    if (!$ids) return [];
    $result=[];
    foreach (array_chunk($ids,400) as $batch) {
        $slots=implode(',',array_fill(0,count($batch),'?'));
        foreach ([false,true] as $renew) {
            $sql=$renew ? "SELECT s.id_user uid,s.time stamp,s.price amount FROM service_other s WHERE s.id_user IN ($slots)"
                : "SELECT i.id_user uid,i.time_sell stamp,i.price_product amount FROM invoice i WHERE i.id_user IN ($slots)";
            foreach (promoSql($db,$sql.' AND '.promoHistoryFilter($renew),$batch) as $row) {
                $uid=$row['uid'];
                $result[$uid]??=['count'=>0,'volume'=>0];
                $result[$uid]['count']++;
                $stamp=(string)$row['stamp'];
                $time=ctype_digit($stamp)?(int)$stamp:(int)strtotime($stamp);
                if ($time>=$since) $result[$uid]['volume']+=(int)$row['amount'];
            }
        }
    }
    return $result;
}

function clubReport(PDO $db,string $owner): array
{
    $levels=clubLevels(promoRules($db));
    $groups=$near=[];
    foreach (array_merge([clubPosition([],0)['tier']],$levels) as $level) {
        $groups[$level['id']]=['tier'=>$level,'members'=>[],'estimate'=>0];
    }
    $users=promoSql($db,"SELECT id,username,namecustom FROM user WHERE id<>? AND LOWER(User_Status)='active' ORDER BY id",[$owner])->fetchAll(PDO::FETCH_ASSOC);
    $history=clubHistoryBatch($db,array_column($users,'id'),time()-30*86400);
    foreach ($users as $user) {
        $h=$history[$user['id']]??['count'=>0,'volume'=>0];
        $p=clubPosition($levels,$h['count']);
        $tier=$p['tier'];
        $id=$tier['id'];
        $name=$user['username'] && $user['username']!=='none' ? '@'.$user['username'] : ($user['namecustom']==='none'?'':$user['namecustom']);
        $member=['id'=>$user['id'],'label'=>mb_substr($name,0,36)]+$p;
        $groups[$id]['members'][]=$member;
        $groups[$id]['estimate']+=(int)round($h['volume']*$tier['percent']/100);
        if ($p['left']===1) $near[]=$member;
    }
    return compact('groups','near');
}

function clubAlerts(PDO $db): bool
{
    return promoSql($db,"SELECT value FROM config WHERE scope='club' AND name='alerts'")->fetchColumn()==='1';
}

function clubSetAlerts(PDO $db,string $actor,string $value): void
{
    if (!in_array($value,['0','1'],true)) throw new InvalidArgumentException();
    promoSetup($db);
    $db->beginTransaction();
    try {
        if ($value==='1' && !clubAlerts($db)) {
            $db->exec("DELETE FROM config WHERE scope='club_progress'");
        }
        promoSql($db,"REPLACE INTO config(scope,name,value) VALUES ('club','alerts',?)",[$value]);
        promoSql($db,"INSERT INTO panel_audit(occurred,actor,event_name,outcome,subject,detail,address)
            VALUES (?,?,'promotion.alerts','success','club',?,'')",[time(),$actor,$value]);
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

// The first observation establishes a baseline. Claim advances atomically
// before sending so concurrent jobs and retrying jobs cannot duplicate alerts.
function clubNotify(PDO $db,string $owner,callable $send): void
{
    if (!clubAlerts($db)) return;
    $levels=clubLevels(promoRules($db));
    if (!$levels) return;
    $ids=promoSql($db,"SELECT id FROM user WHERE id<>? AND LOWER(User_Status)='active'",[$owner])->fetchAll(PDO::FETCH_COLUMN);
    $history=clubHistoryBatch($db,$ids,PHP_INT_MAX);
    $insert=promoLock($db)?'INSERT IGNORE':'INSERT OR IGNORE';
    $limit=20;
    foreach ($ids as $uid) {
        if (!ctype_digit((string)$uid) || strlen((string)$uid)>20) continue;
        $count=$history[$uid]['count']??0;
        $tier=clubPosition($levels,$count)['tier'];
        if (promoSql($db,"$insert INTO config(scope,name,value) VALUES ('club_progress',?,?)",[$uid,$count])->rowCount()) continue;
        $old=(int)promoSql($db,"SELECT value FROM config WHERE scope='club_progress' AND name=?",[$uid])->fetchColumn();
        if ($count<=$old) continue;
        if (promoSql($db,"UPDATE config SET value=? WHERE scope='club_progress' AND name=? AND value=?",[$count,$uid,(string)$old])->rowCount()
            && $tier['minimum']>$old) {
            $send($uid,'🎉 به سطح '.$tier['title'].' رسیدید! تخفیف وفاداری شما تا '.$tier['percent'].'٪ است. /loyalty');
            if (--$limit===0) break;
        }
    }
}

function promoOptions(PDO $db,string $kind,string $query,string $uid,string $server): array
{
    $q='%'.mb_substr(trim($query," @"),0,64).'%';
    if ($kind==='user') {
        $stmt=promoSql($db,"SELECT id,username,namecustom FROM user WHERE id LIKE ? OR username LIKE ? OR namecustom LIKE ?
            ORDER BY id LIMIT 50",[$q,$q,$q]);
        $rows=[];
        foreach ($stmt as $u) {
            $label=implode(' · ',array_filter([$u['namecustom'],$u['username'],$u['id']],static fn($v)=>$v && $v!=='none'));
            $rows[]=['id'=>(string)$u['id'],'label'=>$label];
        }
        return $rows;
    }
    if ($kind==='server') {
        $stmt=promoSql($db,"SELECT code_panel AS id,name_panel AS label FROM marzban_panel
            WHERE name_panel LIKE ? OR code_panel LIKE ? ORDER BY name_panel LIMIT 50",[$q,$q]);
    } elseif ($kind==='product') {
        $sql="SELECT DISTINCT code_product AS id,name_product AS label FROM product WHERE status_product<>'disable'
            AND (name_product LIKE ? OR code_product LIKE ?)";
        $params=[$q,$q];
        if ($uid!=='') {
            $sql.=' AND agent=(SELECT agent FROM user WHERE id=?)';
            $params[]=$uid;
        }
        if ($server!=='') {
            $sql.=" AND (Location='/all' OR Location=(SELECT name_panel FROM marzban_panel WHERE code_panel=?))";
            $params[]=$server;
        }
        $stmt=promoSql($db,$sql.' ORDER BY label LIMIT 50',$params);
    } else throw new InvalidArgumentException('selector');
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
