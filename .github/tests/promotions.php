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
