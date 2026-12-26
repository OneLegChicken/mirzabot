<?php
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../../backend/promotions.php';
require_once __DIR__.'/../../backend/configuration.php';
require_once __DIR__.'/../../backend/payment_orders.php';
require_once __DIR__.'/../../backend/promo_telegram.php';

function checkPromo($ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function clearSelectCache($table) {}
function sendmessage($uid,$text,$buttons,$format) {
    global $sent;
    $sent=[$text,json_decode($buttons,true,512,JSON_THROW_ON_ERROR)];
}
$pdo=new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE config(scope TEXT,name TEXT,value TEXT, PRIMARY KEY(scope,name));
    CREATE TABLE user(id TEXT,pricediscount INT,agent TEXT);
    CREATE TABLE product(code_product TEXT,price_product INT,agent TEXT,Location TEXT);
    CREATE TABLE marzban_panel(code_panel TEXT,name_panel TEXT);
    CREATE TABLE invoice(id_user TEXT,Status TEXT,price_product INT,time_sell INT,id_payment TEXT,username TEXT);
    CREATE TABLE service_other(id_user TEXT,type TEXT,status TEXT,price INT,time TEXT,id_payment TEXT,username TEXT);
    CREATE TABLE cancel_service(id_user TEXT,username TEXT,status TEXT);
    CREATE TABLE payment_report(id_order TEXT,receipt_review TEXT,payment_Status TEXT);
    CREATE TABLE discountsell(id INT,codeDiscount TEXT,useuser INT,usedDiscount INT,limitDiscount INT,time INT);
    CREATE TABLE giftcodeconsumed(id_user TEXT,code TEXT);
    INSERT INTO discountsell VALUES (1,'SAVE',1,0,3,0);
    INSERT INTO config VALUES ('shop','chashbackextend','5');
    INSERT INTO user VALUES('7',15,'f'),('8',0,'f');
    INSERT INTO product VALUES('P',100000,'f','/all');
    INSERT INTO marzban_panel VALUES('S','North')");
$user=$pdo->query('SELECT * FROM user')->fetch();
$product=$pdo->query('SELECT * FROM product')->fetch();
$panel=$pdo->query('SELECT * FROM marzban_panel')->fetch();
$now=promoTime('۱۴۰۵/۱۰/۰۴ ۱۲:۳۰');
checkPromo(promoDay($now)->format('Y-m-d H:i w')==='2026-12-25 12:30 5','Persian date');
try { promoTime('1405/12/31 10:00'); throw new RuntimeException('invalid date'); } catch (InvalidArgumentException) {}
$quote=fn($type='buy',$ref=null,$token=null,$at=null)=>promoQuote($pdo,$user,$product,$panel,$type,['price'=>20,'codeDiscount'=>'SAVE'],$ref,$token,$at??$now);
checkPromo($quote('renew')['net']===80000,'never stack');
checkPromo(consumeDiscountCode('SAVE','7') && !consumeDiscountCode('SAVE','7'),'coupon per-user limit');
$cfg=['title'=>'Weekend','kind'=>'first','percent'=>40,'cap'=>33000,'floor'=>70000,'weekdays'=>'45',
    'start'=>'1405/10/04 12:30','end'=>'1405/10/04 14:00','daily'=>30000,'budget'=>30000,'product'=>'P','panel'=>'S','customer'=>'7'];
$id=promoChange($pdo,'owner','create',$cfg);
checkPromo($quote()['winner']==='coupon','paused');
$preview=['uid'=>'7','server'=>'S','sku'=>'P','operation'=>'buy','at'=>$cfg['start'],'campaign'=>$id];
checkPromo(promoPreview($pdo,$preview)['net']===70000,'draft preview');
checkPromo(!$pdo->query('SELECT COUNT(*) FROM promotion_orders')->fetchColumn(),'preview is read only');
promoChange($pdo,'owner','enable',['campaign'=>$id]);
checkPromo($quote('buy',null,null,$now-1)['winner']==='coupon','start');
checkPromo($quote('buy',null,null,$now+5400)['winner']==='coupon','exclusive end');
checkPromo($quote('renew')['winner']==='coupon','purchase only');
checkPromo(promoPreview($pdo,['uid'=>'8']+$preview)['net']===100000,'customer filter');
$q=$quote();
checkPromo($q['net']===70000 && $q['campaign']===$id,'floor');
$quote('buy','buy:a',$q['token']);
try { $quote('buy','buy:b',$q['token']); throw new RuntimeException('stale quote'); } catch (DomainException) {}
checkPromo(!$pdo->inTransaction(),'rollback');
promoFinish($pdo,'buy:a',false);
$quote('buy','buy:b',$q['token']);
promoFinish($pdo,'buy:b',true);
promoFinish($pdo,'buy:b',false);
$stats=promoStats($pdo,$id,'7','2026-12-25');
checkPromo($stats['revenue']===70000 && $stats['granted']===30000 && $quote()['winner']==='coupon','settlement and budget');
$pdo->exec("INSERT INTO invoice VALUES('7','active',50000,1700000000,'p1','one'),('7','active',50000,1700000000,'p2','two'),
    ('7','active',50000,1700000000,'p3','three'),('7','unpaid',50000,1700000000,'p4','four');
    INSERT INTO payment_report VALUES('p1','fraud','paid'),('p2',NULL,'refunded');
    INSERT INTO service_other VALUES('7','extend_user','paid',100,'1700000010',NULL,'three')");
checkPromo(promoHistory($pdo,'7')===[2,1700000010],'qualified history');
foreach (['loyal','inactive','renew'] as $priority=>$kind) {
    $next=promoChange($pdo,'owner','create',['kind'=>$kind,'title'=>$kind,'percent'=>30,'priority'=>$priority,'minimum'=>2,'days'=>30]);
    promoChange($pdo,'owner','enable',['campaign'=>$next]);
    checkPromo($quote('renew')['campaign']===$next,'tie priority '.$kind);
}
promoTelegram($pdo,'owner','promo:pause:'.$next,'');
checkPromo($quote('renew')['title']==='inactive','Telegram pause');
promoTelegram($pdo,'owner','','/promo new Bronze|loyal|3|3');
checkPromo(str_contains($sent[0],'Bronze'),'Telegram create');
checkPromo($pdo->query('SELECT COUNT(*) FROM panel_audit')->fetchColumn()===10,'audit history');
echo "Promotion checks passed\n";

$pdo->exec("ALTER TABLE user ADD COLUMN User_Status TEXT DEFAULT 'Active'");
$id=promoChange($pdo,'owner','create',['title'=>'Return','kind'=>'inactive','days'=>60,'percent'=>25,'notify'=>'1']);
$notified=[];
$send=static function($id,$msg) use (&$notified) { $notified[]=$id; };
promoNotices($pdo,$send,$now);
checkPromo(!$notified,'no draft outreach');
promoChange($pdo,'owner','enable',['campaign'=>$id]);
promoNotices($pdo,$send,$now);
promoNotices($pdo,$send,$now);
checkPromo($notified===['7'],'once per inactive customer');
echo "Notice checks passed\n";

function step($step,$id) { global $lastStep; $lastStep=$step; }
function panelRequire($role) { checkPromo($role==='owner','owner-only view'); }
function csrf_token() { return 'fixture'; }
$pdo->exec("ALTER TABLE product ADD name_product TEXT DEFAULT 'Plan';
    ALTER TABLE product ADD status_product TEXT DEFAULT 'active';
    ALTER TABLE user ADD username TEXT DEFAULT 'none';
    ALTER TABLE user ADD namecustom TEXT DEFAULT 'none';
    UPDATE user SET username='alex', namecustom='Ali' WHERE id='7';
    INSERT INTO user(id,username,agent) VALUES('99','owner','f'),('13','blocked','f');
    UPDATE user SET User_Status='block' WHERE id='13';
    INSERT INTO marzban_panel VALUES ('W','West');
    INSERT INTO product VALUES ('only',50000,'f','North','North plan','active'),
        ('other',60000,'n','North','Dealer','active'),('off',0,'f','North','Hidden','disable')");
checkPromo(promoOptions($pdo,'user','@alex','','')[0]['id']==='7','username search');
checkPromo(promoOptions($pdo,'user','Ali','','')[0]['id']==='7','customer name');
checkPromo(promoOptions($pdo,'server','Nort','','')[0]['id']==='S','server name');
checkPromo(array_column(promoOptions($pdo,'product','','7','S'),'id')===['only','P'],'agent, global and enabled products');
checkPromo(array_column(promoOptions($pdo,'product','','7','W'),'id')===['P'],'server switch');
checkPromo(clubHistoryBatch($pdo,['7','8'],0)[7]['count']===promoHistory($pdo,'7')[0],'history parity');
$levels=clubLevels(promoRules($pdo));
$loyal=$levels[0]['id'];
checkPromo(clubPosition($levels,1)['left']===1,'distance');
checkPromo(clubPosition($levels,2)['progress']===100,'highest tier');
checkPromo(str_contains(clubCard($pdo,'7'),'30,000'),'paid savings');
checkPromo(count(clubReport($pdo,'99')['groups'][$loyal]['members'])===1,'tier members');
checkPromo(count(clubReport($pdo,'99')['groups']['base']['members'])===1,'exclude owner and blocked');
$alerts=[];
$collect=static function($uid,$message) use (&$alerts) { $alerts[]=(string)$uid; };
clubNotify($pdo,'99',$collect);
checkPromo(!$alerts && !clubAlerts($pdo),'off by default');
clubSetAlerts($pdo,'99','1');
clubNotify($pdo,'99',$collect);
checkPromo(!$alerts,'silent baseline');
promoSql($pdo,"INSERT INTO invoice VALUES ('8','active',10000,?,NULL,'new')",[time()]);
checkPromo(count(clubReport($pdo,'99')['near'])===1,'approaching next level');
promoSql($pdo,"INSERT INTO invoice VALUES ('8','active',10000,?,NULL,'new2')",[time()]);
clubNotify($pdo,'99',$collect);
clubNotify($pdo,'99',$collect);
checkPromo($alerts===['8'],'single tier alert');
checkPromo(clubReport($pdo,'99')['groups'][$loyal]['estimate']===6000,'30 day estimate');
promoChange($pdo,'99','budget',['campaign'=>$loyal,'daily'=>'8000','budget'=>'50000']);
checkPromo(promoRules($pdo)[$loyal]['daily']===8000,'budget edit');
promoTelegram($pdo,'99','promo:club','');
checkPromo(str_contains($sent[0],'loyal'),'Telegram report');
function pressPromo($index=0) {
    global $pdo,$sent;
    $callback=$sent[1]['inline_keyboard'][$index][0]['callback_data'];
    checkPromo(strlen($callback)<=64,'callback length');
    promoTelegram($pdo,'99',$callback,'');
}
promoTelegram($pdo,'99','promo:new:loyal','');
foreach (['Test tier','40','6'] as $value) promoTelegram($pdo,'99','promo:input',$value);
for ($i=0;$i<6;$i++) pressPromo(count($sent[1]['inline_keyboard'])-2);
foreach (['0','0'] as $value) promoTelegram($pdo,'99','promo:input',$value);
pressPromo();
$draft=array_values(array_filter(promoRules($pdo),fn($r)=>$r['title']==='Test tier'));
checkPromo(count($draft)===1 && !$draft[0]['enabled'] && $draft[0]['minimum']===6,'paused wizard draft');
promoTelegram($pdo,'99','promo:preview','');
foreach (['alex','North','only'] as $query) {
    promoTelegram($pdo,'99','promo:input',$query);
    pressPromo();
}
pressPromo();
pressPromo();
checkPromo(str_contains($sent[0],'50,000') && $lastStep==='home','Telegram simulator');
$owner='99';
$factor=true;
foreach (['fa','en'] as $panelLang) {
    ob_start();
    require __DIR__.'/../../panel/inc/promotions.php';
    $html=ob_get_clean();
    checkPromo(substr_count($html,'data-picker=')===6 && str_contains($html,'data-price')
        && str_contains($html,'user.php?id=7') && str_contains($html,'name="code"'),'owner view');
}
require __DIR__.'/dashboard.php';
echo "Customer club and promotion menu checks passed\n";
