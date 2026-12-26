<?php
// Run from promotions.php against the isolated customer and club fixtures.
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../../backend/dashboard.php';
function telegram($method,$data) {
    global $apiWorks,$request;
    $request=[$method,$data];
    return ['ok'=>$apiWorks,'result'=>['message_id'=>42]];
}
checkPromo(dashboardMode($pdo,'8','modern')===['classic',false],'safe upgrade default');
dashboardAdmin($pdo,'8','99','dashadmin:save:choice');
dashboardAdmin($pdo,'99','99','dashadmin:pick:choice');
checkPromo(dashboardPolicy($pdo)==='classic','only owner confirmation changes policy');
dashboardAdmin($pdo,'99','99','dashadmin:save:choice');
checkPromo(dashboardMode($pdo,'8')===['modern',true],'modern default when selectable');
dashboardMode($pdo,'8','classic');
checkPromo(dashboardMode($pdo,'8')===['classic',true] && dashboardMode($pdo,'7')===['modern',true],'isolated preferences');
dashboardSetPolicy($pdo,'99','99','modern');
checkPromo(dashboardMode($pdo,'8','classic')===['modern',false],'locked mode');
dashboardSetPolicy($pdo,'99','99','choice');
checkPromo(dashboardMode($pdo,'8')===['classic',true],'remembered choice');
checkPromo(dashboardMode($pdo,'8','modern')===['modern',true],'switch back');
checkPromo($pdo->query("SELECT COUNT(*) FROM panel_audit WHERE event_name='dashboard.mode'")->fetchColumn()==3,'audited');
$actions=dashboardActions([[['text'=>'text_sell'],['text'=>'text_help'],['text'=>'unknown']]],
    ['text_sell'=>'Buy','text_help'=>'Help','text_agentpanel'=>'Agent']);
checkPromo(count($actions)===2 && !isset($actions['text_agentpanel']),'respect configured keys');
$apiWorks=true;
$lang=['users'=>['orderTracking'=>['button'=>'Orders']],'Admin'=>['panelAdmin'=>'Admin']];
foreach (['fa','en','ar','zh','ru'] as $locale) {
    $fixture=['lang'=>$locale,'Balance'=>123456];
    checkPromo(dashboardSend($pdo,'8',$fixture,$actions,$lang,false,true),'rich delivery');
    [$method,$data]=$request;
    $blocks=json_decode($data['rich_message'],true,512,JSON_THROW_ON_ERROR)['blocks'];
    checkPromo($method==='sendRichMessage' && $data['chat_id']==='8' && $blocks[1]['type']==='table'
        && str_contains($blocks[1]['cells'][0][1]['text'],'123,456'),'wallet summary');
    $buttons=[];
    foreach ($blocks as $block) foreach ($block['buttons']??[] as $button) {
        checkPromo(strlen($button['callback_data'])<=64,'Telegram callback limit');
        $buttons[]=$button['callback_data'];
    }
    checkPromo(in_array('dash:classic',$buttons) && in_array('dash:go:text_sell',$buttons)
        && !in_array('admin',$buttons) && in_array('trackorders:1',$buttons),'menu access');
}
$apiWorks=false;
checkPromo(!dashboardSend($pdo,'8',$fixture,$actions,$lang,true,false),'rejected payload triggers fallback');
checkPromo(!str_contains($request[1]['rich_message'],'dash:classic') && str_contains($request[1]['rich_message'],'"admin"'),'locked admin menu');
$lang['users']['text_start']='Welcome';
$keyboard=json_encode(['keyboard'=>[[['text'=>'Shop']]]]);
dashboardHome($pdo,'8',$fixture,$actions,$lang,true,$keyboard);
checkPromo($sent[0]==='Welcome' && $sent[1]['keyboard'][0][0]['text']==='Shop'
    && count($sent[1]['keyboard'])===2,'usable reply keyboard after failure');
$inline=json_decode(dashboardClassicKeyboard('{"inline_keyboard":[]}',true,'Modern'),true);
checkPromo($inline['inline_keyboard'][0][0]['callback_data']==='dash:modern','classic inline switch');
checkPromo(dashboardClassicKeyboard($keyboard,false,'Modern')===$keyboard,'unchanged classic');
require __DIR__.'/customer_views.php';
require __DIR__.'/plan_builder.php';
echo "Dashboard checks passed\n";
