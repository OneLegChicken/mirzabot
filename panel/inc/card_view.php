<?php
panelRequire('owner');
require_once dirname(__DIR__, 2) . '/backend/card_telegram.php';
$fa = $panelLang === 'fa';
$l = cardLabels($fa);
$esc = static fn($s)=>htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$policy = cardPolicy();
$states = ['pending','held','flagged','fraud','verified'];
$state = in_array($_GET['state'] ?? '',$states,true) ? $_GET['state'] : 'pending';
$offset = min(10000000,max(0,(int)($_GET['offset'] ?? 0)));
$receipts = cardQueue($pdo,$state,$offset);
$credentials = static function() use ($factor,$securityText,$esc,$fa) { ?>
    <input type="hidden" name="_csrf" value="<?= $esc(csrf_token()) ?>">
    <label><?= $fa ? 'رمز عبور فعلی' : 'Current password' ?>
        <input type="password" class="input" name="current_password" required autocomplete="current-password">
    </label>
    <?php if ($factor): ?>
        <label><?= $fa ? 'کد برنامه تأیید' : 'Authenticator code' ?>
            <input class="input" name="code" required inputmode="numeric" autocomplete="one-time-code">
        </label>
    <?php endif ?>
<?php }; ?>
<div class="card">
    <div class="card-body" style="display:grid;gap:14px">
        <h2 class="card-title"><?= $l['title'] ?> · <?= $l[$policy['mode']] ?></h2>
        <p><?= $l['warning'] ?> <?= $l['manual'] ?></p>
        <p><?= $esc(cardReport($pdo,$l)) ?></p>
        <?php $page = max(0,min(100000,(int)($_GET['restricted_page'] ?? 0)));
        $ids = cardRestrictedList($pdo,$page*10); ?>
        <details <?= $page ? 'open':'' ?>>
            <summary style="cursor:pointer"><?= $l['restricted'] ?></summary>
            <?php foreach (array_slice($ids,0,10) as $uid): ?>
                <a class="btn btn-ghost" href="user.php?id=<?= (int)$uid ?>"><?= $esc($uid) ?></a>
            <?php endforeach ?>
            <?php if (!$ids) echo '—'; ?>
            <?php if ($page): ?><a href="?tab=receipts&amp;restricted_page=<?= $page-1 ?>"><?= $l['back'] ?></a><?php endif ?>
            <?php if (count($ids)>10): ?><a href="?tab=receipts&amp;restricted_page=<?= $page+1 ?>"><?= $l['next'] ?></a><?php endif ?>
        </details>
        <details>
            <summary style="cursor:pointer"><?= $l['menu'] ?> · <?= $l['minutes'] ?> <?= $policy['minutes'] ?></summary>
            <form method="post" style="display:grid;gap:14px;margin-top:16px">
                <input type="hidden" name="action" value="receipt_policy">
                <div style="display:flex;gap:16px;flex-wrap:wrap">
                    <?php foreach (['off','all','returning'] as $mode): ?>
                        <label><input type="radio" name="mode" value="<?= $mode ?>" <?= $mode === $policy['mode'] ? 'checked':'' ?>> <?= $l[$mode] ?></label>
                    <?php endforeach ?>
                </div>
                <div style="display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(min(220px,100%),1fr))">
                    <?php foreach (['minutes'=>1440,'minimum'=>1000,'maximum'=>2147483647,'daily'=>100,'pending'=>100] as $field=>$max): ?>
                        <label><?= $l[$field==='pending'?'limit':$field] ?>
                            <input class="input" type="number" dir="ltr" name="<?= $field ?>" required min="<?= $field==='maximum'?0:1 ?>" max="<?= $max ?>" value="<?= $policy[$field] ?>">
                        </label>
                    <?php endforeach ?>
                </div>
                <h3><?= $l['limits'] ?> · <?= $l['checks'] ?></h3>
                <p><?= $l['units'] ?> <?= $l['ocr_note'] ?> <?= $l['switch_hint'] ?></p>
                <div style="display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(min(240px,100%),1fr))">
                    <?php foreach (cardRiskFields() as $key=>[$default,$min,$max]): ?>
                        <label><?= $l[$key] ?>
                            <?php if ($max===1): ?>
                                <select class="input" name="<?= $key ?>">
                                    <option value="0"><?= $l['off'] ?></option>
                                    <option value="1" <?= $policy[$key] ? 'selected':'' ?>><?= $l['on'] ?></option>
                                </select>
                            <?php else: ?>
                                <input class="input" name="<?= $key ?>" type="number" dir="ltr" required min="<?= $min ?>" max="<?= $max ?>" value="<?= $policy[$key] ?>">
                            <?php endif ?>
                        </label>
                    <?php endforeach ?>
                </div>
                <p><?= $l['exceptions'] ?> · <?= $esc(card_autoconfirm_mode()) ?> · Telegram</p>
                <label><?= $fa ? 'تأیید خودکار مستقل ارز دیجیتال آفلاین' : 'Separate offline crypto approval' ?>
                    <select class="input" name="offline">
                        <option value="offauto"><?= $l['off'] ?></option>
                        <option value="onauto" <?= config_get('pay','autoconfirmcart')==='onauto'?'selected':'' ?>><?= $fa ? 'روشن' : 'On' ?></option>
                    </select>
                </label>
                <?php $credentials() ?>
                <button class="btn btn-primary"><?= $l['save'] ?></button>
            </form>
        </details>
        <nav style="display:flex;gap:8px;flex-wrap:wrap">
            <?php foreach ($states as $filter): ?>
                <a class="btn <?= $state===$filter?'btn-primary':'btn-ghost' ?>" href="?tab=receipts&amp;state=<?= $filter ?>"><?= $l[$filter] ?></a>
            <?php endforeach ?>
        </nav>
        <?php if (!$receipts): ?><p role="status"><?= $l['empty'] ?></p><?php endif ?>
    </div>
</div>
<?php foreach (array_slice($receipts,0,5) as $receipt):
    $id = (int)$receipt['id'];
    $options = cardActions($receipt);
?>
<article class="card" style="margin-top:14px">
    <div class="card-body" style="display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(min(290px,100%),1fr))">
        <a href="receipt.php?id=<?= $id ?>" target="_blank" rel="noopener">
            <img src="receipt.php?id=<?= $id ?>" loading="lazy" alt="<?= $l['photo'] ?> #<?= $id ?>" style="width:100%;max-height:320px;object-fit:contain;background:var(--sf2);border-radius:10px">
        </a>
        <div style="display:grid;gap:12px;overflow-wrap:anywhere">
            <div style="white-space:pre-line"><?= $esc(cardSummary($pdo,$receipt,$l)) ?></div>
            <details><summary style="cursor:pointer"><?= $l['history'] ?></summary>
                <?php foreach (cardHistory($pdo,$receipt['id_user']) as $line): ?><p><?= $esc($line) ?></p><?php endforeach ?>
            </details>
            <?php foreach (['receipt_blocked'=>'block','receipt_suspended'=>'suspend','receipt_reversed'=>'reverse'] as $field=>$label):
                if ($receipt[$field]): ?><p>✓ <?= $l[$label] ?> · <?= date('Y-m-d H:i',$receipt[$field]) ?></p><?php endif; endforeach ?>
            <?php if ($options): ?>
                <form method="post" style="display:grid;gap:12px">
                    <input type="hidden" name="action" value="receipt_action">
                    <input type="hidden" name="receipt" value="<?= $id ?>">
                    <input type="hidden" name="state" value="<?= $state ?>">
                    <?php foreach ($options as $decision): ?>
                        <label><input required type="radio" name="decision" value="<?= $decision ?>"> <?= $l[$decision] ?>
                            <?= $decision==='reverse' ? number_format($receipt['receipt_credit']) : '' ?></label>
                    <?php endforeach ?>
                    <?php $credentials() ?>
                    <label><input type="checkbox" name="confirm" required value="1"> <?= $l['confirm'] ?> #<?= $id ?></label>
                    <button class="btn btn-primary"><?= $l['confirm'] ?></button>
                </form>
            <?php endif ?>
        </div>
    </div>
</article>
<?php endforeach ?>
<nav style="display:flex;gap:8px;margin-top:12px">
    <?php if ($offset): ?><a class="btn btn-ghost" href="?tab=receipts&amp;state=<?= $state ?>&amp;offset=<?= max(0,$offset-5) ?>"><?= $l['back'] ?></a><?php endif ?>
    <?php if (count($receipts)>5): ?><a class="btn btn-ghost" href="?tab=receipts&amp;state=<?= $state ?>&amp;offset=<?= $offset+5 ?>"><?= $l['next'] ?></a><?php endif ?>
</nav>
