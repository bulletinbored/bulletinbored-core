(function () {
    'use strict';

    function init() {
        var modal = document.getElementById('report-modal');
        if (!modal) return;

        var typeField = document.getElementById('report-target-type');
        var idField = document.getElementById('report-target-id');

        document.addEventListener('click', function (event) {
            var btn = event.target.closest ? event.target.closest('.post-report-btn') : null;
            if (!btn) return;
            event.preventDefault();
            if (typeField) typeField.value = btn.getAttribute('data-report-type') || '';
            if (idField) idField.value = btn.getAttribute('data-report-id') || '';
            if (typeof modal.showModal === 'function') {
                modal.showModal();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
