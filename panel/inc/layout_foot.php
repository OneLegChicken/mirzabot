<?php ?>
    <?php require_once dirname(__DIR__, 2) . '/legal.php'; ?>
    <footer dir="ltr" style="margin-top:32px;text-align:center;font-size:.85rem"><?= mirzaLegalNotice() ?></footer>
  </main>
</div>

<nav class="bottom-nav">
  <div class="bottom-nav-row">
    <?php if (panelCan('records')): ?>
    <a href="index.php"   class="bnav-item <?= ($activeNav??'')==='dashboard'?'active':''?>"><?= icon('dashboard',22) ?><span><?= $textbotlang['panel']['layoutFooterCopyright'] ?></span></a>
    <a href="users.php"   class="bnav-item <?= ($activeNav??'')==='users'?'active':''?>"><?= icon('users',22) ?><span><?= $textbotlang['panel']['layoutFooterVersion'] ?></span></a>
    <a href="invoice.php" class="bnav-item <?= ($activeNav??'')==='invoice'?'active':''?>"><?= icon('invoice',22) ?><span><?= $textbotlang['panel']['layoutFooterPoweredBy'] ?></span></a>
    <a href="payment.php" class="bnav-item <?= ($activeNav??'')==='payment'?'active':''?>"><?= icon('card',22) ?><span><?= $textbotlang['panel']['layoutFooterLinkSupport'] ?></span></a>
    <?php endif; ?>
    <a href="settings.php"class="bnav-item <?= ($activeNav??'')==='settings'?'active':''?>"><?= icon('settings',22) ?><span><?= $textbotlang['panel']['layoutFooterLinkDocs'] ?></span></a>
  </div>
</nav>
</div>

<script src="js/app.js?v=<?= filemtime(__DIR__ . '/../js/app.js') ?>"></script>
</body>
</html>
