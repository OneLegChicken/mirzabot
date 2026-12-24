<?php
// Keep the bot token server-side. Never follow redirects or serve arbitrary files.
function receiptFetch(string $url, int $limit): string
{
    $ch = curl_init($url);
    $bytes = '';
    curl_setopt_array($ch, [
        CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>12, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_WRITEFUNCTION=>static function($ch,$part) use (&$bytes,$limit) {
            if (strlen($bytes)+strlen($part)>$limit) return 0;
            $bytes .= $part;
            return strlen($part);
        },
    ]);
    if (!curl_exec($ch) || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200) return '';
    return $bytes;
}
function cardPhoto(string $file): string
{
    global $APIKEY;
    if (empty($APIKEY) || !function_exists('curl_init')) return '';
    $meta = json_decode(receiptFetch('https://api.telegram.org/bot' . $APIKEY . '/getFile?file_id='
        . rawurlencode($file),65536),true);
    $path = $meta['result']['file_path'] ?? '';
    if (!preg_match('~^photos/[A-Za-z0-9_-]+\.jpe?g$~iD',$path)) {
        return '';
    }
    $data = receiptFetch('https://api.telegram.org/file/bot' . $APIKEY . '/' . $path, 10000000);
    if (!str_starts_with($data, "\xff\xd8\xff")) {
        return '';
    }
    return $data;
}

function cardDigits(string $text): string
{
    return strtr($text,array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')));
}

function cardParseText(string $text): array
{
    $text = cardDigits(str_replace(["\u{200c}","\u{200f}"],' ',$text));
    preg_match('/(?:مبلغ|amount)\h*[:\-]?\h*([0-9][0-9,٬ ]{0,20})\h*(تومان|ریال|toman|rial)/iu',$text,$a);
    preg_match('/(?:پیگیری|مرجع|رهگیری|reference|tracking|ref)\h*[:#\-]?\h*([0-9]{6,24})(?![0-9])/iu',$text,$r);
    preg_match('~\b((?:14|13|20)\d{2})[/-](\d{1,2})[/-](\d{1,2})\b~u',$text,$d);
    $amount = $a ? (int)preg_replace('/\D/','',$a[1]) : null;
    if ($a && in_array(strtolower($a[2]),['ریال','rial'],true)) {
        $amount = $amount % 10 === 0 ? intdiv($amount,10) : null;
    }
    return ['amount'=>$amount,'date'=>$d ? sprintf('%04d-%02d-%02d',$d[1],$d[2],$d[3]) : null,
        'last4'=>$r ? substr($r[1],-4) : null,'ref'=>$r ? hash('sha256','bank:'.$r[1]) : null];
}

function cardFingerprint(GdImage $image): string
{
    $small = imagecreatetruecolor(9,8);
    imagecopyresampled($small,$image,0,0,0,0,9,8,imagesx($image),imagesy($image));
    imagefilter($small,IMG_FILTER_GRAYSCALE);
    $hex = '';
    for ($y=0;$y<8;$y++) {
        $row = 0;
        for ($x=0;$x<8;$x++) {
            $row = ($row<<1) | (int)(imagecolorat($small,$x,$y)>imagecolorat($small,$x+1,$y));
        }
        $hex .= sprintf('%02x',$row);
    }
    return $hex;
}

// Only the re-encoded image reaches the local program. No shell, public
// temporary files, external OCR service, or retained raw text.
function cardLocalText(GdImage $image): string
{
    if (!function_exists('proc_open') || !is_executable('/usr/bin/timeout') || !is_executable('/usr/bin/tesseract')) return '';
    $in = tmpfile();
    $out = tmpfile();
    if (!$in || !$out || !imagepng($image,$in)) return '';
    rewind($in);
    $proc = proc_open(['/usr/bin/timeout','-k','1','8','/usr/bin/tesseract','stdin','stdout','-l','eng+fas','--psm','6'],
        [$in,$out,['file','/dev/null','w']],$pipes,null,['OMP_THREAD_LIMIT'=>'1','PATH'=>'/usr/bin']);
    if (!$proc || proc_close($proc)!==0) return '';
    rewind($out);
    return (string)fread($out,32768);
}

function cardAnalyze(string $bytes, bool $ocr): array
{
    $info = @getimagesizefromstring($bytes);
    if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0]*$info[1]>5000000 || !function_exists('imagecreatefromstring')) return [];
    $image = @imagecreatefromstring($bytes);
    if (!$image) return [];
    $scan = ['hash'=>cardFingerprint($image)];
    if ($ocr) $scan += cardParseText(cardLocalText($image));
    return $scan;
}

// Save only if this is still the photo that was fetched. Network and OCR
// work run before the claim transaction and never while a user is locked.
function cardStoreScan(PDO $db, array $p, array $scan): bool
{
    $hash = $scan['hash'] ?? null;
    $ref = $scan['ref'] ?? null;
    unset($scan['hash'],$scan['ref']);
    $db->beginTransaction();
    try {
        $updated = cardQuery($db,"UPDATE payment_report SET receipt_hash=?,receipt_ref=?,receipt_scan=?
        WHERE id=? AND Payment_Method='cart to cart' AND receipt_scan='queued'
        AND BINARY receipt_file_id=BINARY ? AND receipt_file_unique_id=?",
        [$hash,$ref,json_encode($scan),$p['id'],$p['receipt_file_id'],$p['receipt_file_unique_id']])->rowCount()===1;
        if (!$updated) return false;
        if ($ref) {
            // Keep the previous reference protected even after photo replacement.
            cardQuery($db,"INSERT INTO payment_receipt_photo (photo_key,payment_id) VALUES (UNHEX(?),?)
                ON DUPLICATE KEY UPDATE payment_id=payment_receipt_photo.payment_id",[$ref,$p['id']]);
        }
        $db->commit();
        return true;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

// Compare eight bytes directly so SQL numeric conversion and platform
// integer width cannot affect the distance. Bound each read by primary key.
function cardPhotoDistance(string $a,string $b): int
{
    if (!preg_match('/^[0-9a-f]{16}$/Di',$a) || !preg_match('/^[0-9a-f]{16}$/Di',$b)) {
        throw new InvalidArgumentException('Invalid receipt fingerprint');
    }
    static $bits = null;
    $bits ??= array_map(fn($i)=>substr_count(decbin($i),'1'),range(0,255));
    $xor = hex2bin($a) ^ hex2bin($b);
    $distance = 0;
    for ($i=0;$i<8;$i++) $distance += $bits[ord($xor[$i])];
    return $distance;
}

function cardSimilarPhoto(PDO $db,array $p,int $limit): bool
{
    $after = 0;
    do {
        $rows = cardQuery($db,"SELECT id,receipt_hash FROM payment_report
            WHERE id>? AND id<>? AND receipt_hash IS NOT NULL ORDER BY id LIMIT 512",
            [$after,$p['id']])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if (cardPhotoDistance($row['receipt_hash'],$p['receipt_hash']) <= $limit) return true;
            $after = $row['id'];
        }
    } while (count($rows)===512);
    return false;
}

function cardScanReason(PDO $db, array $p, array $policy, int $now): ?string
{
    if (!$policy['similarity'] && !$policy['ocr']) return null;
    if (empty($p['receipt_hash'])) return 'unreadable';
    if (!empty($p['receipt_ref']) && cardQuery($db,"SELECT 1 FROM payment_receipt_photo WHERE photo_key=UNHEX(?) AND payment_id<>? LIMIT 1",
        [$p['receipt_ref'],$p['id']])->fetchColumn()) return 'reference';
    if ($policy['similarity'] && cardSimilarPhoto($db,$p,$policy['distance'])) return 'similar';
    if (!$policy['ocr']) return null;
    $scan = json_decode((string)$p['receipt_scan'],true);
    if (!$p['receipt_ref'] || empty($scan['amount']) || empty($scan['date'])) return 'unreadable';
    $dates = [];
    foreach ([$now,$now-86400] as $at) {
        $dates[] = date('Y-m-d',$at);
        if (function_exists('jdate')) $dates[] = cardDigits(jdate('Y-m-d',$at));
    }
    return $scan['amount'] === cardAmount($p) && in_array($scan['date'],$dates,true) ? null : 'mismatch';
}

// Bound the amount of Telegram and OCR work per dispatcher run. Include
// already reviewed submissions so early manual decisions still leave evidence.
function cardScanBatch(PDO $db,array $policy): void
{
    $jobs = cardQuery($db,"SELECT * FROM payment_report WHERE Payment_Method='cart to cart'
        AND receipt_scan='queued' AND receipt_file_id IS NOT NULL AND receipt_file_unique_id IS NOT NULL
        ORDER BY id LIMIT 4")->fetchAll(PDO::FETCH_ASSOC);
    $deadline = time()+20;
    foreach ($jobs as $p) {
        if (time()>$deadline) break;
        try {
            $scan = cardAnalyze(cardPhoto($p['receipt_file_id']),(bool)$policy['ocr']);
        } catch (Throwable $e) {
            $scan = [];
        }
        if (!cardStoreScan($db,$p,$scan)) continue;
        $current = cardViewReceipt($db,(int)$p['id']);
        if (!$current || $current['receipt_origin']!=='hold' || $current['receipt_risk']) continue;
        $reason = cardDuplicate($db,$current) ? 'duplicate' : cardScanReason($db,$current,$policy,time());
        if (!$reason) continue;
        panelAccessSchema($db);
        if (cardQuery($db,"UPDATE payment_report SET receipt_risk=? WHERE id=? AND receipt_origin='hold'
            AND receipt_risk IS NULL AND receipt_file_id=? AND payment_Status='waiting'",
            [$reason,$p['id'],$p['receipt_file_id']])->rowCount()) {
            cardAudit($db,'cron','hold',(int)$p['id'],'reason='.$reason);
            cardNotify($db,(int)$p['id'],(string)($GLOBALS['adminnumber'] ?? ''),'',null);
        }
    }
}
