document.querySelectorAll('.customer-control').forEach(function (control) {
    function dismiss() {
        control.open = false;
        control.querySelector('summary').focus();
    }
    control.querySelector('[data-dismiss]').addEventListener('click', dismiss);
    control.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && control.open) dismiss();
    });
    control.addEventListener('toggle', function () {
        if (!control.open) return;
        document.querySelectorAll('.customer-control[open]').forEach(function (other) {
            if (other !== control) other.open = false;
        });
    });
});
