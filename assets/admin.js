/* WooCommerce > משלוח לפי עיר */
(function () {
    'use strict';

    // Regions tab: one more empty row.
    var addRegion = document.getElementById('ccs-add-region');
    if (addRegion) {
        var counter = 1;
        addRegion.addEventListener('click', function () {
            var template = document.getElementById('ccs-region-template');
            var body = document.getElementById('ccs-regions-body');
            var holder = document.createElement('tbody');
            holder.innerHTML = template.innerHTML.replace(/new__i__/g, 'new' + counter++);
            var row = holder.firstElementChild;
            body.appendChild(row);
            row.querySelector('input[type="text"]').focus();
        });
    }

    // Localities tab.
    var rowsBody = document.getElementById('ccs-rows');
    if (!rowsBody) {
        return;
    }

    // Same rule as Store::normalize() in PHP.
    function norm(text) {
        return String(text || '')
            .replace(/[\s"'׳״`\-־–().,]+/g, '')
            .replace(/יי/g, 'י')
            .replace(/וו/g, 'ו');
    }

    var rows = Array.prototype.slice.call(rowsBody.rows).map(function (tr) {
        var select = tr.querySelector('select.ccs-region');
        return { tr: tr, select: select, check: tr.querySelector('.ccs-check'), name: select.getAttribute('data-name'), original: select.value };
    });
    var search = document.getElementById('ccs-search');
    var filterRegion = document.getElementById('ccs-filter-region');
    var filterDistrict = document.getElementById('ccs-filter-district');
    var shown = document.getElementById('ccs-shown');
    var pending = document.getElementById('ccs-pending');
    var changesInput = document.getElementById('ccs-changes');
    var checkAll = document.getElementById('ccs-check-all');
    var changes = {};
    var submitting = false;

    function applyFilter() {
        var term = norm(search.value);
        var region = filterRegion.value;
        var district = filterDistrict.value;
        var count = 0;
        rows.forEach(function (row) {
            var ok = (term === '' || row.tr.getAttribute('data-n').indexOf(term) > -1)
                && (region === '*' || row.select.value === region)
                && (district === '*' || row.tr.getAttribute('data-d') === district);
            row.tr.hidden = !ok;
            if (!ok) {
                row.check.checked = false;
            }
            if (ok) {
                count++;
            }
        });
        shown.textContent = 'מוצגים ' + count + ' מתוך ' + rows.length;
        checkAll.checked = false;
    }

    function record(row) {
        if (row.select.value === row.original) {
            delete changes[row.name];
            row.tr.classList.remove('ccs-changed');
        } else {
            changes[row.name] = row.select.value;
            row.tr.classList.add('ccs-changed');
        }
        var n = Object.keys(changes).length;
        changesInput.value = JSON.stringify(changes);
        pending.textContent = n ? n + ' שינויים שעדיין לא נשמרו' : '';
    }

    rows.forEach(function (row) {
        row.select.addEventListener('change', function () {
            record(row);
        });
    });
    search.addEventListener('input', applyFilter);
    filterRegion.addEventListener('change', applyFilter);
    filterDistrict.addEventListener('change', applyFilter);

    checkAll.addEventListener('change', function () {
        rows.forEach(function (row) {
            if (!row.tr.hidden) {
                row.check.checked = checkAll.checked;
            }
        });
    });

    document.getElementById('ccs-bulk-apply').addEventListener('click', function () {
        var target = document.getElementById('ccs-bulk-region').value;
        rows.forEach(function (row) {
            if (row.check.checked && !row.tr.hidden) {
                row.select.value = target;
                record(row);
                row.check.checked = false;
            }
        });
        checkAll.checked = false;
    });

    document.getElementById('ccs-map-form').addEventListener('submit', function () {
        submitting = true;
    });
    window.addEventListener('beforeunload', function (event) {
        if (!submitting && Object.keys(changes).length) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    applyFilter();
})();
