<?php
// Run with promotions.php on the same isolated purchase and loyalty fixture.
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../../backend/plan_builder.php';
require_once __DIR__.'/../../backend/subscriptions.php';
function usernameMethodKey($key) { return $key; }
function planReject(callable $run,string $why): void {
    try { $run(); } catch (DomainException $e) { return; }
    throw new RuntimeException($why);
}
$pdo->exec("ALTER TABLE user ADD Processing_value TEXT;
    ALTER TABLE user ADD Processing_value_one TEXT;
    ALTER TABLE user ADD step TEXT DEFAULT 'home';
    ALTER TABLE user ADD Balance INTEGER DEFAULT 1000;
    ALTER TABLE invoice ADD Service_location TEXT");
$server=['status'=>'active','type'=>'nodex','agent'=>'all','hide_user'=>'[]','MethodUsername'=>'numericIdRandom',
    'customvolume'=>'{"f":"1"}','maintime'=>'{"f":1}','maxtime'=>'{"f":180}','mainvolume'=>'{"f":1}',
    'maxvolume'=>'{"f":3000}','pricecustomtime'=>'{"f":700}','pricecustomvolume'=>'{"f":3000}'];
foreach ($server as $field=>$v) {
    $pdo->exec("ALTER TABLE marzban_panel ADD $field TEXT");
    promoSql($pdo,"UPDATE marzban_panel SET $field=? WHERE code_panel='S'",[$v]);
}
$context=json_encode(['name_panel'=>'North','nameconfig'=>'Personal']);
promoSql($pdo,'UPDATE user SET Processing_value=? WHERE id=?',[$context,'8']);
$loadUser=fn()=>promoSql($pdo,"SELECT * FROM user WHERE id='8'")->fetch(PDO::FETCH_ASSOC);
$loadPanel=fn()=>promoSql($pdo,"SELECT * FROM marzban_panel WHERE code_panel='S'")->fetch(PDO::FETCH_ASSOC);
$u=$loadUser();
$p=$loadPanel();
$limits=planAvailability($pdo,$p,$u);
foreach ([['agent'=>'n'],['hide_user'=>'["8"]'],['status'=>'disable'],['customvolume'=>'{}'],['type'=>'Manualsale'],
          ['pricecustomtime'=>'{"f":-100}'],['mainvolume'=>'{"f":4000}']] as $override) {
    planReject(fn()=>planLimits($override+$p,$u,false),'invalid server accepted');
}
planReject(fn()=>planAvailability($pdo,['limit_panel'=>0]+$p,$u),'full server');
checkPromo(planLimits(['customvolume'=>'{}']+$p,$u,true)===$limits,'custom-only server');
$apiWorks=true;
$before=$pdo->query('SELECT COUNT(*) FROM promotion_orders')->fetchColumn();
checkPromo(planOpen($pdo,$u,$p,'Back'),'open');
$stateOf=fn($row)=>json_decode($row['Processing_value_one'],true);
$opFor=fn($row,$op)=>'plan:'.$stateOf($row)['nonce'].':'.$op;
$tap=function($op) use ($pdo,$loadUser,$opFor) {
    $row=$loadUser();
    return planHandle($pdo,$row,42,$opFor($row,$op),'Back');
};
$u=$loadUser();
$old=$opFor($u,'g100');
planReject(fn()=>planRead($u,43,$old,time()),'wrong message');
planReject(fn()=>planRead($u,42,$old,time()+901),'expired');
planReject(fn()=>planRead($u,42,'plan:00000000000000000000:review',time()),'invalid nonce');
foreach (['g-1','d-10','g999999','g2','d0','price:0'] as $bad) planReject(fn()=>$tap($bad),'invalid action');
$tap('g100');
planReject(fn()=>planRead($loadUser(),42,$old,time()),'stale revision');
planReject(fn()=>planSave($pdo,$u,'payment','x','x'),'stale write');
$tap('d30');
$tap('g+10');
$tap('g-10');
$s=$stateOf($loadUser());
checkPromo($s['d']===30 && $s['g']===100,'presets and steps');
$capped=planQuote($pdo,$u,$p,$limits,30,100);
checkPromo($capped['saving']===0,'campaign budget enforced');
promoChange($pdo,'99','budget',['campaign'=>$loyal,'daily'=>'200000','budget'=>'500000']);
$tap('refresh');
$q=planQuote($pdo,$u,$p,$limits,30,100);
checkPromo($q['base']===321000 && $q['saving']>0 && $q['net']===$q['base']-$q['saving'],'live loyalty');
foreach (['fa','en','ru','zh'] as $locale) {
    $blocks=planBlocks($s,$limits,$q,['lang'=>$locale]+$u,'Back');
    $payload=json_encode($blocks,JSON_THROW_ON_ERROR);
    checkPromo(str_contains($payload,number_format($q['net'])) && str_contains($payload,number_format($q['net']-1000)),'wallet gap');
    foreach ($blocks as $block) foreach ($block['buttons']??[] as $button) {
        checkPromo(isset($button['disabled']) || strlen($button['callback_data'])<=64,'Telegram button');
    }
}
promoSql($pdo,'UPDATE marzban_panel SET pricecustomtime=? WHERE code_panel=?',['{"f":800}','S']);
checkPromo($tap('review')===null && $loadUser()['step']==='plan_builder','must refresh changed price');
checkPromo($tap('review')==='30','continue with reviewed price');
$u=$loadUser();
checkPromo($u['step']==='getvolumecustomuser' && $u['Processing_value_one']==='100','normal checkout handoff');
checkPromo(json_decode($u['Processing_value'],true)['nameconfig']==='Personal','note retained');
checkPromo($before===$pdo->query('SELECT COUNT(*) FROM promotion_orders')->fetchColumn(),'no reservations during preview');
$pdo->exec("UPDATE user SET step='payment', Processing_value_one='customvolume_30_100' WHERE id='8'");
$u=$loadUser();
$p=$loadPanel();
$product=['Service_time'=>'30','Volume_constraint'=>'100','code_product'=>'customvolume','price_product'=>324000];
$q=promoQuote($pdo,$u,$product,$p,'buy');
$other=promoQuote($pdo,$u,['Service_time'=>'45','Volume_constraint'=>'96']+$product,$p,'buy');
checkPromo($q['token']!==$other['token'],'equal price different plan');
$confirm=fn($ref,$at)=>promoQuote($pdo,$u,$product,$p,'buy',null,$ref,$q['token'],$at);
planReject(fn()=>$confirm('buy:expired',time()+901),'expired invoice');
promoSql($pdo,'UPDATE marzban_panel SET pricecustomtime=? WHERE code_panel=?',['{"f":810}','S']);
planReject(fn()=>$confirm('buy:stale',time()),'rate changed after invoice');
promoSql($pdo,'UPDATE marzban_panel SET pricecustomtime=? WHERE code_panel=?',['{"f":800}','S']);
$confirm('buy:builder',time());
planReject(fn()=>$confirm('buy:duplicate',time()),'duplicate invoice');
$pdo->exec("UPDATE marzban_panel SET MethodUsername='customUsername' WHERE code_panel='S'");
promoSql($pdo,"UPDATE user SET Processing_value=?,step='home' WHERE id='8'",[$context]);
checkPromo(planOpen($pdo,$loadUser(),$loadPanel(),'Back') && $tap('review')==='1'
    && $loadUser()['step']==='getvolumecustomusername','custom username');
$pdo->exec("UPDATE user SET step='payment', Processing_value_one='customvolume_1_1' WHERE id='8'");
$plain=$loadUser();
$small=['Service_time'=>'1','Volume_constraint'=>'1','code_product'=>'customvolume','price_product'=>3800];
$voucher=['price'=>90,'codeDiscount'=>'FIXTURE'];
$discounted=promoQuote($pdo,$plain,$small,$loadPanel(),'buy',$voucher);
checkPromo($discounted['net']===380 && $discounted['winner']==='coupon','only best discount applied');
$pay=fn()=>promoQuote($pdo,$plain,$small,$loadPanel(),'buy',$voucher,'buy:coupon',$discounted['token']);
$pay();
planReject($pay,'coupon checkout repeated without a campaign');
promoSql($pdo,"UPDATE user SET Processing_value=?,step='home' WHERE id='8'",[$context]);
checkPromo(planOpen($pdo,$loadUser(),$loadPanel(),'Back') && $tap('manual')==='manual','manual override');
checkPromo(planOpen($pdo,$loadUser(),$loadPanel(),'Back'),'reopen');
checkPromo($tap('back')==='back' && $loadUser()['step']==='home','cancel builder');
checkPromo(planOpen($pdo,$loadUser(),$loadPanel(),'Back'),'reopen after cancel');
$apiWorks=false;
checkPromo($tap('g5')==='manual' && !planOpen($pdo,$loadUser(),$loadPanel(),'Back'),'classic fallback');
echo "Interactive subscription builder passed\n";
