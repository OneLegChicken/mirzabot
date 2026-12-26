<?php
// The promotions fixture supplies actual club history, including renewals.
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../../backend/customer_views.php';
require_once __DIR__.'/../../customer_orders.php';
$viewDb=new PDO('sqlite::memory:');
$viewDb->exec("CREATE TABLE payment_report(id INTEGER PRIMARY KEY,id_user TEXT,price INTEGER,fee_amount INTEGER,
    gross_amount INTEGER,payment_Status TEXT,bottype TEXT,Payment_Method TEXT,time TEXT);
    INSERT INTO payment_report VALUES
    (1,'8',999,0,0,'paid','','card','2026-01-01'),
    (2,'8',1200,100,0,'paid','','card','2026-01-02'),
    (3,'8',1000,250,1350,'waiting',NULL,'card','2026-01-03'),
    (4,'8',4000,0,0,'unpaid','','card','2026-01-04'),
    (5,'9',8000,0,0,'paid','','card','2026-01-05'),
    (6,'8',8000,0,0,'paid','','add balance by admin','2026-01-06'),
    (7,'8',8000,0,0,'paid','other','card','2026-01-07')");
$profile=['id'=>'8','Balance'=>0,'affiliatescount'=>0];
$callbacks=static function($blocks) {
    $out=[];
    foreach ($blocks as $block) foreach ($block['buttons']??[] as $button) {
        checkPromo($button['text']!=='' && strlen($button['callback_data'])<=64,'valid customer button');
        $out[]=$button['callback_data'];
    }
    return $out;
};
checkPromo(str_ends_with(viewProgress(-2),' 0%') && str_ends_with(viewProgress(105),' 100%'),'progress boundaries');
$apiWorks=true;
foreach (['fa','en','ru','zh'] as $locale) {
    $lang=require __DIR__.'/../../lang/'.$locale.'.php';
    $words=dashboardLabels($locale);
    $l=customerViewLabels($locale);
    $home=dashboardBlocks($words,['accountwallet'=>'Wallet'],0,['title'=>'Standard','percent'=>0],'Orders',null,false);
    checkPromo(in_array('dash:account',$callbacks($home["blocks"])) && in_array('dash:go:accountwallet',$callbacks($home["blocks"])),'separate home links');
    $wallet=customerWalletView($viewDb,'8',$profile,$lang,$words,$l);
    $links=$callbacks($wallet);
    checkPromo(array_values(preg_grep('/^trackpay:/',$links))===['trackpay:4','trackpay:3','trackpay:2'],'payment scope and recency');
    $json=json_encode($wallet,JSON_THROW_ON_ERROR);
    checkPromo(str_contains($json,'1,300') && str_contains($json,'1,350') && !str_contains($json,'8,000'),'fees and gross');
    checkPromo(in_array('Add_Balance',$links) && in_array('Discount',$links),'wallet actions');
    checkPromo(!preg_grep('/^trackpay:/',$callbacks(customerWalletView($viewDb,'0',$profile,$lang,$words,$l))),'empty wallet');
    $account=customerAccountView($profile,$lang,$words,$l,'Standard','2026',3,'<b>Customer</b>',false);
    checkPromo(!in_array('services:all:1',$callbacks($account)) && in_array('dash:wallet',$callbacks($account)),'respect service visibility');
    $club=customerClubView($pdo,'8',$words,$l);
    checkPromo(in_array('club_status',$callbacks($club)) && $club[1]['type']==='table','loyalty details');
    $rows=[[viewAction('Open','product_12:renewal:2')],[viewAction('Next','services:renewal:3')]];
    $list=customerServiceListView($lang,$rows,'renewal',60,2,3);
    checkPromo($callbacks($list)===['product_12:renewal:2','services:renewal:3'],'retain filters');
    $detail=customerServiceView($l,'client','Active','Monthly','1 GB','9 GB','2027','<b>Usage</b>',
        json_encode(['inline_keyboard'=>[[viewAction('Back','services:renewal:2')]]]));
    checkPromo(!str_contains(json_encode($detail),'100%'),'unlimited services have no quota bar');
    checkPromo($callbacks($detail)===['services:renewal:2'],'only authorized controls');
    checkPromo(customerView('8',27,fn()=>$detail) && $request[0]==='editMessageText'
        && $request[1]['message_id']===27 && $request[1]['chat_id']==='8','edit in place');
    checkPromo(customerView('8',0,fn()=>$wallet) && $request[0]==='sendRichMessage' && !isset($request[1]['message_id']),'command reply');
}
$apiWorks=false;
checkPromo(!customerView('8',12,fn()=>$detail),'classic fallback');
echo "Customer account, wallet, service and club views passed\n";
