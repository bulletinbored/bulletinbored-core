(function() {
    'use strict';

    function init() {
        var list = document.getElementById('github-langs-list');
        var loading = document.getElementById('github-langs-loading');
        if (!list) return;

        var errorBox = document.getElementById('github-langs-error');

        var codes = Object.keys(LANGUAGE_STATUS).filter(function(code) {
            return LANGUAGE_STATUS[code] && LANGUAGE_STATUS[code].remote;
        });
        
        // Hide loading spinner
        if (loading) loading.classList.add('d-none');
        
        if (codes.length === 0) {
            errorBox.textContent = NO_LANGUAGES_TEXT;
            errorBox.classList.remove('d-none');
            return;
        }

        var table = document.createElement('table');
        table.className = 'table table-bordered';
        table.innerHTML = '<thead><tr><th>' + esc(CODE_TEXT) + '</th><th>' + esc(FILE_TEXT) + '</th><th>' + esc(ACTION_TEXT) + '</th></tr></thead><tbody></tbody>';
        var tbody = table.querySelector('tbody');

        codes.forEach(function(code) {
            var status = LANGUAGE_STATUS[code] || {};
            var isInstalled = !!status.installed;
            var updateAvailable = !!status.update_available;

            var actionCell;
            var btnClass = 'btn btn-sm w-100';
            if (!isInstalled) {
                actionCell = '<form method="POST" class="d-inline w-100">'
                    + '<input type="hidden" name="csrf_token" value="' + CSRF_TOKEN + '">'
                    + '<input type="hidden" name="install_github_lang" value="1">'
                    + '<input type="hidden" name="lang_code" value="' + esc(code) + '">'
                    + '<button type="submit" class="' + btnClass + ' btn-primary">' + esc(INSTALL_TEXT) + '</button></form>';
            } else if (updateAvailable) {
                actionCell = '<span class="badge bg-warning text-dark me-1">' + esc(UPDATE_AVAILABLE_TEXT) + '</span>'
                    + '<a class="' + btnClass + ' btn-warning" href="' + esc(UPDATE_MANAGER_URL) + '">' + esc(UPDATE_MANAGER_TEXT) + '</a>';
            } else {
                actionCell = '<button type="button" class="' + btnClass + ' btn-success" disabled>' + esc(INSTALLED_TEXT) + '</button>';
            }

            var tr = document.createElement('tr');
            tr.innerHTML = '<td>' + esc(code) + '</td><td>' + esc(status.file || (code + '.json')) + '</td><td>' + actionCell + '</td>';
            tbody.appendChild(tr);
        });
        list.appendChild(table);
    }

    function esc(str) {
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
