(function () {
    const link = document.getElementById('history-link');
    const orderUrl = link.getAttribute('href');
    const tabs = { activity: 'Activity', orders: 'Orders', pay: 'Pay', refs: 'Refs' };
    window.switchTab = function (selected) {
        Object.entries(tabs).forEach(function ([key, suffix]) {
            const button = document.getElementById('tab' + suffix);
            const panel = document.getElementById('pane' + suffix);
            if (!button || !panel) return;
            button.setAttribute('aria-controls', panel.id);
            button.setAttribute('aria-pressed', String(key === selected));
            panel.hidden = key !== selected;
            panel.style.display = panel.hidden ? 'none' : 'block';
        });
        link.hidden = selected !== 'orders' && selected !== 'pay';
        link.href = selected === 'pay' ? orderUrl.replace('invoice.php', 'payment.php') : orderUrl;
    };
    switchTab('activity');
})();
