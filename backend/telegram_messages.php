<?php

function splitTelegramText($text, $limit = 4096)
{
    $utf16Length = fn($value) => strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2;
    $text = (string) $text;
    if ($utf16Length($text) <= $limit) {
        return [$text];
    }
    $chunks = [];
    $current = '';
    foreach (explode("\n", $text) as $line) {
        while ($utf16Length($line) > $limit) {
            if ($current !== '') {
                $chunks[] = $current;
                $current = '';
            }
            $part = mb_substr($line, 0, $limit);
            while ($utf16Length($part) > $limit) {
                $part = mb_substr($part, 0, -1);
            }
            $chunks[] = $part;
            $line = mb_substr($line, mb_strlen($part));
        }
        $candidate = $current === '' ? $line : $current . "\n" . $line;
        if ($utf16Length($candidate) > $limit) {
            $chunks[] = $current;
            $current = $line;
        } else {
            $current = $candidate;
        }
    }
    if ($current !== '') {
        $chunks[] = $current;
    }
    return $chunks;
}
function sendmessage($chat_id,$text,$keyboard,$parse_mode,$bot_token = null){
    if (isTelegramChatIdEmpty($chat_id)) {
        return ['ok' => false];
    }
    $chunks = splitTelegramText($text);
    $result = ['ok' => false];
    foreach ($chunks as $index => $chunk) {
        $result = telegram('sendmessage', [
            'chat_id' => $chat_id,
            'text' => $chunk,
            'reply_markup' => $index == count($chunks) - 1 ? $keyboard : null,
            'parse_mode' => $parse_mode,
        ], $bot_token);
    }
    return $result;
}
function sendDocument($chat_id, $documentPath, $caption) {
        return telegram('sendDocument',[
        'chat_id' => $chat_id,
        'document' => new CURLFile($documentPath),
        'caption' => $caption,
        ]);
}

function forwardMessage($chat_id,$message_id,$chat_id_user){
    return telegram('forwardMessage',[
        'from_chat_id'=> $chat_id,
        'message_id'=> $message_id,
        'chat_id'=> $chat_id_user,
    ]);
}
function sendphoto($chat_id,$photoid,$caption){
    telegram('sendphoto',[
        'chat_id' => $chat_id,
        'photo'=> $photoid,
        'caption'=> $caption,
    ]);
}
function sendvideo($chat_id,$videoid,$caption){
    telegram('sendvideo',[
        'chat_id' => $chat_id,
        'video'=> $videoid,
        'caption'=> $caption,
    ]);
}
function Editmessagetext($chat_id, $message_id, $text, $keyboard,$parse_mode = 'HTML'){
    return telegram('editmessagetext', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $text,
        'reply_markup' => $keyboard,
        'parse_mode' => $parse_mode,

    ]);
}
 function deletemessage($chat_id, $message_id){
  telegram('deletemessage', [
'chat_id' => $chat_id,
'message_id' => $message_id,
]);
 }
function getFileddire($photoid){
  return telegram('getFile', [
'file_id' => $photoid,
]);
 }
function pinmessage($from_id,$message_id){
  return telegram('pinChatMessage', [
'chat_id' => $from_id,
'message_id' => $message_id,
]);
 }
 function unpinmessage($from_id){
  return telegram('unpinAllChatMessages', [
'chat_id' => $from_id,
]);
 }
  function answerInlineQuery($inline_query_id,$results){
  return telegram('answerInlineQuery', [
      "inline_query_id" => $inline_query_id,
        "results" => json_encode($results)
]);
 }
