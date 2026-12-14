(function () {
    'use strict';

    var root = document.querySelector('.dashboard-page');
    var dataEl = document.getElementById('dashboard-data');
    if (!root || !dataEl) return;

    var DATA = {};
    try {
        DATA = JSON.parse(dataEl.textContent || '{}');
    } catch (err) {
        console.warn('[booking-management.js] Data booking tidak valid:', err);
        return;
    }

    var bookings = DATA.bookings || {};
    var bookingOrder = Array.isArray(DATA.booking_order) ? DATA.booking_order.slice() : [];
    var statusLabels = DATA.statusLabels || { check: 'Check', pending: 'Pending', confirmed: 'Confirmed', rejected: 'Rejected' };
    var PER_PAGE = DATA.perPage || 6;
    var fetchUrl = root.getAttribute('data-fetch-endpoint') || '';
    var verifyUrl = root.getAttribute('data-verify-endpoint') || '';
    var deleteUrl = root.getAttribute('data-delete-endpoint') || '';

    var MONTHS_ID = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    var REJECTION_CATEGORIES = [
        { value: 'wrong_receipt', label: 'Invalid / Wrong Receipt', target: 'payment' },
        { value: 'insufficient_funds', label: 'Insufficient Amount', target: 'payment' },
        { value: 'schedule_conflict', label: 'Schedule Conflict', target: 'request' }
    ];

    function $(id) { return document.getElementById(id); }

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function (m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
        });
    }

    function resolveReceiptSrc(raw) {
        var val = String(raw || '').trim();
        if (!val) return '';
        if (/^data:/i.test(val)) {
            return val.replace(/[\r\n\s]+/g, '');
        }
        if (/^(https?:\/\/|\.\.\/|\/)/i.test(val)) {
            return val;
        }
        if (/^uploads\//i.test(val)) {
            return '../' + val;
        }
        return '../uploads/receipts/' + encodeURIComponent(val);
    }

    function isPrivateAccepted(b) {
        if (!b) return false;
        var idStr = String(b.id || '');
        var isPrivateReq = Boolean(b.is_private_request) || idStr.indexOf('req-') === 0;
        var reqStatus = String(b.private_status || b.booking_status || b.request_status || b.approval_status || '').trim().toLowerCase();

        if (
            reqStatus === 'accepted' ||
            reqStatus === 'approved' ||
            reqStatus === 'confirmed' ||
            reqStatus === 'completed' ||
            reqStatus === 'waiting_payment' ||
            reqStatus === 'waiting_verification'
        ) {
            return true;
        }
        if (b.is_accepted || b.private_accepted) {
            return true;
        }
        if (!isPrivateReq && idStr !== '') {
            return true;
        }
        return String(b.status || '').trim().toLowerCase() === 'confirmed';
    }

    function renderClassTypeCell(b) {
        var rawType = String((b && (b.class_type || b.type_class || b.type)) || 'Regular').trim() || 'Regular';
        if (rawType.toLowerCase() === 'private') {
            if (isPrivateAccepted(b)) {
                return '<span class="class-type-text" title="Private class (Accepted)">Private</span>';
            }
            return '<span class="class-type-text class-type-text--pending" title="Private class (Waiting for approval)">' +
                '<span>Private</span>' +
                '<i class="ph-bold ph-clock-countdown class-type-text__icon" aria-hidden="true"></i>' +
                '</span>';
        }
        return escapeHtml(rawType.charAt(0).toUpperCase() + rawType.slice(1).toLowerCase());
    }

    function renderDateCell(b) {
        var html = String((b && b.date_table) || '');
        var isResched = Boolean(b && (b.is_rescheduled === true || b.is_rescheduled === 't' || b.is_rescheduled === 1));
        if (isResched && html.indexOf('rescheduled-tag') === -1) {
            var origTitle = b.original_date_label ? ' title="Initial booking: ' + escapeHtml(b.original_date_label) + '"' : '';
            html += '<br><span class="rescheduled-tag"' + origTitle + '>&#8635; Rescheduled</span>';
        }
        return html;
    }

    function formatIsoDate(iso) {
        var p = (iso || '').split('-');
        if (p.length !== 3) return iso;
        return parseInt(p[2], 10) + ' ' + MONTHS_ID[parseInt(p[1], 10) - 1] + ' ' + p[0];
    }

    function isReqPrivateItem(id, map) {
        var key = String(id || '');
        if (/^req-/i.test(key)) return true;
        var item = map && map[key];
        return Boolean(item && item.is_private_request);
    }

    function extractNumericId(id) {
        var match = String(id || '').match(/(\d+)/);
        return match ? parseInt(match[1], 10) : NaN;
    }

    function compareBookingIds(a, b, map) {
        var aIsReq = isReqPrivateItem(a, map);
        var bIsReq = isReqPrivateItem(b, map);

        // 1. Khusus req private (#REQ-...) selalu paling atas
        if (aIsReq && !bIsReq) return -1;
        if (!aIsReq && bIsReq) return 1;

        // 2. Booking/request terbaru (ID terbesar) berada di paling atas;
        //    Payment Receipt mengikuti urutan booking tanpa diprioritaskan ke atas.
        var numA = extractNumericId(a);
        var numB = extractNumericId(b);
        if (!isNaN(numA) && !isNaN(numB) && numA !== numB) {
            return numB - numA;
        }
        return String(b).localeCompare(String(a));
    }

    function getSortedBookingIds(map) {
        return Object.keys(map || {}).sort(function (a, b) {
            return compareBookingIds(a, b, map);
        });
    }

    var toastTimer = null;
    function toast(message, isError) {
        var el = $('dashToast');
        if (!el) return;
        el.textContent = message;
        el.classList.toggle('is-error', !!isError);
        el.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { el.hidden = true; }, 3200);
    }

    function postToEndpoint(url, fields) {
        if (!url) return Promise.resolve({ success: false, message: 'Endpoint not configured.' });

        var body = new FormData();
        Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
        body.append('csrf_token', DATA.csrf || '');

        return fetch(url, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (res) {
                return res.json().catch(function () {
                    return { success: res.ok, message: res.ok ? '' : 'HTTP ' + res.status };
                }).then(function (json) {
                    if (!res.ok) json.success = false;
                    return json;
                });
            })
            .catch(function (err) {
                console.warn('[booking-management.js] Request gagal:', err);
                return { success: false, message: err.message || 'Network error' };
            });
    }

    var tbody = $('bookingsBody');
    var emptyRow = $('bookingsEmpty');
    var searchInput = $('filterSearch');
    var dateInput = $('filterDate');
    var dateText = $('filterDateText');
    var dateClear = $('filterDateClear');
    var statusSel = $('filterStatus');
    var pageNumbers = $('pageNumbers');
    var pagePrev = $('pagePrev');
    var pageNext = $('pageNext');
    var pagination = $('pagination');

    var state = { q: '', date: '', status: '', page: 1 };

    function allRows() {
        return tbody ? Array.prototype.slice.call(tbody.querySelectorAll('tr[data-id]')) : [];
    }

    function matches(row) {
        if (state.status && row.getAttribute('data-status') !== state.status) return false;
        if (state.date && row.getAttribute('data-date') !== state.date) return false;
        if (state.q) {
            var id = row.getAttribute('data-id').toLowerCase();
            var item = bookings[row.getAttribute('data-id')];
            var disp = item && item.display_id ? item.display_id.toLowerCase().replace(/^#/, '') : '';
            var name = row.getAttribute('data-name') || '';
            if (id.indexOf(state.q) === -1 && disp.indexOf(state.q) === -1 && name.indexOf(state.q) === -1) return false;
        }
        return true;
    }

    function pageList(current, total) {
        if (total <= 5) {
            var all = [];
            for (var i = 1; i <= total; i++) all.push(i);
            return all;
        }
        var set = {};
        [1, 2, current - 1, current, current + 1, total].forEach(function (n) {
            if (n >= 1 && n <= total) set[n] = true;
        });
        var nums = Object.keys(set).map(Number).sort(function (a, b) { return a - b; });
        var out = [];
        nums.forEach(function (n, idx) {
            if (idx && n - nums[idx - 1] > 1) out.push('…');
            out.push(n);
        });
        return out;
    }

    function renderPagination(totalPages) {
        if (!pageNumbers) return;
        pageNumbers.textContent = '';

        pageList(state.page, totalPages).forEach(function (item) {
            if (item === '…') {
                var dots = document.createElement('span');
                dots.className = 'page-ellipsis';
                dots.textContent = '…';
                pageNumbers.appendChild(dots);
                return;
            }
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'page-btn' + (item === state.page ? ' is-current' : '');
            btn.textContent = String(item);
            btn.setAttribute('data-page', String(item));
            btn.setAttribute('aria-label', 'Page ' + item);
            if (item === state.page) btn.setAttribute('aria-current', 'page');
            pageNumbers.appendChild(btn);
        });

        if (pagePrev) pagePrev.disabled = state.page <= 1;
        if (pageNext) pageNext.disabled = state.page >= totalPages;
    }

    function render() {
        var rows = allRows();
        var filtered = rows.filter(matches);
        var totalPages = Math.max(1, Math.ceil(filtered.length / PER_PAGE));
        state.page = Math.min(Math.max(state.page, 1), totalPages);

        var start = (state.page - 1) * PER_PAGE;
        var visible = filtered.slice(start, start + PER_PAGE);

        rows.forEach(function (row) {
            row.hidden = visible.indexOf(row) === -1;
            row.classList.remove('is-last-visible');
        });
        if (visible.length) visible[visible.length - 1].classList.add('is-last-visible');

        if (emptyRow) emptyRow.hidden = filtered.length > 0;
        if (pagination) pagination.hidden = filtered.length === 0;

        renderPagination(totalPages);
    }

    function resetPageAndRender() {
        state.page = 1;
        render();
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            state.q = searchInput.value.trim().toLowerCase().replace(/^#/, '');
            resetPageAndRender();
        });
    }

    if (statusSel) {
        statusSel.addEventListener('change', function () {
            state.status = statusSel.value;
            statusSel.parentNode.classList.toggle('is-active', !!state.status);
            resetPageAndRender();
        });
    }

    function setDate(iso) {
        state.date = iso || '';
        if (dateInput) dateInput.value = state.date;
        if (dateText) dateText.textContent = state.date ? formatIsoDate(state.date) : 'Date';
        if (dateClear) dateClear.hidden = !state.date;
        if (dateInput && dateInput.parentNode) dateInput.parentNode.classList.toggle('is-active', !!state.date);
        resetPageAndRender();
    }

    if (dateInput) {
        dateInput.addEventListener('change', function () { setDate(dateInput.value); });
        dateInput.addEventListener('click', function () {
            if (typeof dateInput.showPicker === 'function') {
                try { dateInput.showPicker(); } catch (e) { }
            }
        });
    }
    if (dateClear) {
        dateClear.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            setDate('');
        });
    }

    if (pagePrev) pagePrev.addEventListener('click', function () { state.page--; render(); });
    if (pageNext) pageNext.addEventListener('click', function () { state.page++; render(); });
    if (pageNumbers) {
        pageNumbers.addEventListener('click', function (e) {
            var btn = e.target.closest('.page-btn');
            if (!btn) return;
            state.page = parseInt(btn.getAttribute('data-page'), 10);
            render();
        });
    }

    var openOverlay = null;
    var lastFocus = null;
    var pressedOnBackdrop = false;

    function openModal(overlay, trigger) {
        if (openOverlay) closeModal(openOverlay, true);

        lastFocus = trigger || document.activeElement;
        var scrollbar = window.innerWidth - document.documentElement.clientWidth;
        if (scrollbar > 0) document.body.style.paddingRight = scrollbar + 'px';
        document.body.classList.add('dash-modal-open');

        overlay.classList.add('is-open');
        overlay.setAttribute('aria-hidden', 'false');
        var body = overlay.querySelector('.dash-modal__body');
        if (body) body.scrollTop = 0;
        overlay.querySelector('.dash-modal').focus({ preventScroll: true });
        openOverlay = overlay;
    }

    function closeModal(overlay, keepFocusState) {
        if (!overlay || !overlay.classList.contains('is-open')) return;
        overlay.classList.remove('is-open');
        overlay.setAttribute('aria-hidden', 'true');
        openOverlay = null;

        if (keepFocusState) return;
        document.body.classList.remove('dash-modal-open');
        document.body.style.paddingRight = '';
        if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus({ preventScroll: true });
    }

    [$('receiptModal'), $('detailModal')].forEach(function (overlay) {
        if (!overlay) return;

        overlay.querySelectorAll('[data-close]').forEach(function (btn) {
            btn.addEventListener('click', function () { closeModal(overlay); });
        });

        overlay.addEventListener('mousedown', function (e) { pressedOnBackdrop = (e.target === overlay); });
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay && pressedOnBackdrop) closeModal(overlay);
            pressedOnBackdrop = false;
        });
    });

    document.addEventListener('keydown', function (e) {
        if (!openOverlay) return;

        if (e.key === 'Escape') {
            e.preventDefault();
            closeModal(openOverlay);
            return;
        }
        if (e.key === 'Tab') {
            var modal = openOverlay.querySelector('.dash-modal');
            var focusable = Array.prototype.filter.call(
                modal.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'),
                function (el) { return !el.disabled && !el.hidden; }
            );
            if (!focusable.length) return;
            var first = focusable[0];
            var last = focusable[focusable.length - 1];

            if (e.shiftKey && (document.activeElement === first || document.activeElement === modal)) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    function fillFields(overlay, item) {
        overlay.querySelectorAll('[data-field]').forEach(function (el) {
            var v = item[el.getAttribute('data-field')];
            el.textContent = (v === undefined || v === null) ? '' : v;
        });
    }

    var receiptModal = $('receiptModal');
    var receiptImg = $('receiptImage');
    var receiptEmpty = $('receiptEmpty');
    var receiptNote = $('receiptNote');
    var categoryInput = $('rejectionCategory');
    var reasonInput = $('rejectionReason');
    var reasonError = $('rejectionError');
    var btnReject = $('btnReject');
    var btnApprove = $('btnApprove');
    var btnCloseReceipt = $('btnCloseReceipt');
    var activeId = null;

    function isPrivateRequestItem(item) {
        if (!item) return false;
        return Boolean(
            item.is_private_request ||
            /^req-/i.test(String(item.id || ''))
        );
    }

    function resolveSelectedRejectionCategory(item, isPrivateReq) {
        if (!item) return '';
        var direct = String(item.rejection_reason || item.rejection_category || '').trim().toLowerCase();
        if (direct) return direct;

        var note = String(item.admin_note || '').trim().toLowerCase();
        if (!note) return '';

        if (isPrivateReq) {
            if (
                note.indexOf('schedule conflict') !== -1 ||
                note.indexOf('schedule_conflict') !== -1 ||
                note.indexOf('bentrok') !== -1
            ) {
                return 'schedule_conflict';
            }
            return '';
        }

        if (
            note.indexOf('invalid / wrong receipt') !== -1 ||
            note.indexOf('wrong_receipt') !== -1 ||
            note.indexOf('wrong receipt') !== -1
        ) {
            return 'wrong_receipt';
        }
        if (
            note.indexOf('insufficient amount') !== -1 ||
            note.indexOf('insufficient_funds') !== -1 ||
            note.indexOf('insufficient') !== -1
        ) {
            return 'insufficient_funds';
        }
        return '';
    }

    function syncRejectionCategoryOptions(isPrivateReq, selectedValue) {
        if (!categoryInput) return;

        var targetType = isPrivateReq ? 'request' : 'payment';
        var allowedOptions = REJECTION_CATEGORIES.filter(function (opt) {
            return opt.target === targetType;
        });

        categoryInput.innerHTML = '';

        var defaultOpt = document.createElement('option');
        defaultOpt.value = '';
        defaultOpt.textContent = '-- Select Rejection Category --';
        categoryInput.appendChild(defaultOpt);

        allowedOptions.forEach(function (opt) {
            var optionEl = document.createElement('option');
            optionEl.value = opt.value;
            optionEl.textContent = opt.label;
            optionEl.setAttribute('data-for', opt.target);
            categoryInput.appendChild(optionEl);
        });

        var normalizedVal = String(selectedValue || '').trim().toLowerCase();
        var isAllowedVal = allowedOptions.some(function (opt) {
            return opt.value === normalizedVal;
        });

        categoryInput.value = isAllowedVal ? normalizedVal : '';
    }

    function isPackagePaymentItem(item) {
        if (!item) return false;
        var pType = String(item.payment_type || item.payment_type_choice || item.payment_method || '').trim().toLowerCase();
        return Boolean(
            item.is_package ||
            pType === 'package' ||
            pType === 'packages' ||
            pType === 'package_plan' ||
            item.package_name
        );
    }

    function showReceiptEmpty(message, options) {
        var opts = options || {};
        var figureEl = receiptEmpty ? receiptEmpty.closest('.receipt-figure') : null;

        if (receiptImg) {
            receiptImg.onerror = null;
            receiptImg.hidden = true;
            receiptImg.removeAttribute('src');
        }
        if (figureEl) {
            figureEl.classList.toggle('receipt-figure--package', Boolean(opts.isPackage));
        }
        if (receiptEmpty) {
            if (opts.isPackage) {
                var pkgTitle = opts.packageName
                    ? escapeHtml(opts.packageName)
                    : 'Package Plan';
                receiptEmpty.innerHTML =
                    '<span class="receipt-package-badge">' +
                        '<i class="ph-fill ph-package" aria-hidden="true"></i> Paid with Package Plan' +
                    '</span>' +
                    '<strong class="receipt-package-title">' + pkgTitle + '</strong>' +
                    '<span class="receipt-package-desc">1 session has been deducted from the customer\'s active package. No transfer receipt upload is required.</span>';
            } else {
                receiptEmpty.textContent = message;
            }
            receiptEmpty.hidden = false;
        }
    }

    function openReceiptModal(id, trigger) {
        var item = bookings[id];
        if (!item || !receiptModal) return;
        activeId = id;

        fillFields(receiptModal, item);

        var status = item.status || 'pending';
        var isPrivateReq = isPrivateRequestItem(item);
        var isPackagePay = isPackagePaymentItem(item);
        var receiptSrc = resolveReceiptSrc(item.receipt);
        var figureEl = receiptEmpty ? receiptEmpty.closest('.receipt-figure') : null;
        var feedbackBox = $('receiptFeedback');

        var eyebrowEl = receiptModal.querySelector('.dash-modal__eyebrow');
        if (eyebrowEl) {
            if (isPrivateReq) {
                eyebrowEl.textContent = 'Verify Private Request';
            } else if (isPackagePay) {
                eyebrowEl.textContent = 'Payment Details • Package';
            } else {
                eyebrowEl.textContent = 'Verify Payment Receipt';
            }
        }

        if (receiptSrc) {
            if (figureEl) figureEl.classList.remove('receipt-figure--package');
            receiptEmpty.hidden = true;
            receiptImg.hidden = false;
            receiptImg.alt = 'Payment receipt of ' + item.name + ' (' + item.display_id + ')';
            receiptImg.onerror = function () { showReceiptEmpty('The receipt image could not be loaded.'); };
            receiptImg.src = receiptSrc;
        } else if (isPackagePay) {
            showReceiptEmpty('', {
                isPackage: true,
                packageName: item.package_name || ''
            });
        } else {
            showReceiptEmpty(
                isPrivateReq
                    ? 'Private session request — customer will upload payment receipt after you approve this request.'
                    : 'No payment receipt has been uploaded yet.'
            );
        }

        if (feedbackBox) {
            feedbackBox.hidden = isPackagePay && status === 'confirmed';
        }

        if (categoryInput) {
            syncRejectionCategoryOptions(isPrivateReq, resolveSelectedRejectionCategory(item, isPrivateReq));
            categoryInput.classList.remove('is-invalid');
        }

        if (reasonInput) {
            reasonInput.value = item.admin_note || '';
            reasonInput.classList.remove('is-invalid');
            reasonInput.placeholder = isPrivateReq
                ? 'e.g., Schedule conflict, coach unavailable, or approval notes...'
                : 'e.g., Transfer amount does not match, blurry receipt, or wrong destination account...';
        }
        if (reasonError) reasonError.hidden = true;

        receiptNote.classList.toggle('dash-modal__note--package', isPackagePay && status === 'confirmed');

        if (status === 'confirmed' || status === 'rejected') {
            if (categoryInput) categoryInput.disabled = true;
            if (reasonInput) reasonInput.disabled = true;
            if (btnReject) btnReject.hidden = true;
            if (btnApprove) btnApprove.hidden = true;
            if (btnCloseReceipt) btnCloseReceipt.hidden = false;

            receiptNote.hidden = false;
            if (status === 'confirmed') {
                receiptNote.textContent = isPackagePay
                    ? 'Confirmed automatically via Package Plan.'
                    : 'This payment has already been confirmed.';
            } else {
                receiptNote.textContent = isPrivateReq
                    ? 'This private request has been rejected.'
                    : 'This payment has been rejected.';
            }
        } else if (status === 'check' || (isPrivateReq && status === 'pending')) {
            if (categoryInput) categoryInput.disabled = false;
            if (reasonInput) reasonInput.disabled = false;
            if (btnCloseReceipt) btnCloseReceipt.hidden = true;

            if (btnReject) {
                btnReject.hidden = false;
                btnReject.disabled = false;
                btnReject.classList.remove('is-loading');
                btnReject.textContent = 'Reject';
            }

            if (btnApprove) {
                btnApprove.hidden = false;
                btnApprove.disabled = false;
                btnApprove.classList.remove('is-loading');
                btnApprove.textContent = isPrivateReq ? 'Accept Request' : 'Approve';
            }

            receiptNote.hidden = !isPrivateReq;
            receiptNote.textContent = isPrivateReq
                ? (isPackagePay
                    ? 'Accept this request to confirm the session using the customer\'s Package Plan.'
                    : 'Accept this request so the customer can proceed with payment.')
                : '';
        } else {
            if (categoryInput) categoryInput.disabled = true;
            if (reasonInput) reasonInput.disabled = true;
            if (btnCloseReceipt) btnCloseReceipt.hidden = true;

            if (btnReject) {
                btnReject.hidden = false;
                btnReject.disabled = true;
                btnReject.classList.remove('is-loading');
                btnReject.textContent = 'Reject';
            }

            if (btnApprove) {
                btnApprove.hidden = false;
                btnApprove.disabled = true;
                btnApprove.classList.remove('is-loading');
                btnApprove.textContent = 'Approve';
            }

            receiptNote.hidden = false;
            receiptNote.textContent = 'Waiting for the customer to upload a receipt.';
        }

        openModal(receiptModal, trigger);
    }

    function setBookingStatus(id, status, note) {
        if (bookings[id]) {
            bookings[id].status = status;
            if (status === 'confirmed') {
                bookings[id].is_accepted = true;
            }
            if (note !== undefined) bookings[id].admin_note = note;
        }

        var row = tbody ? tbody.querySelector('tr[data-id="' + id + '"]') : null;
        if (!row) return;
        row.setAttribute('data-status', status);

        var typeCell = row.querySelector('.js-class-type-cell');
        if (typeCell && bookings[id]) {
            typeCell.innerHTML = renderClassTypeCell(bookings[id]);
        }

        var badge = row.querySelector('.status-badge');
        if (badge) {
            badge.className = 'status-badge status-badge--' + status + ' js-open-receipt';
            badge.textContent = statusLabels[status] || status;
            badge.setAttribute('aria-label', 'Payment receipt ' + id + ': ' + (statusLabels[status] || status));
        }
    }

    if (btnApprove) {
        btnApprove.addEventListener('click', function () {
            if (!activeId || btnApprove.disabled) return;
            var id = activeId;
            var note = reasonInput ? reasonInput.value.trim() : '';
            var wasPrivateReq = isPrivateRequestItem(bookings[id]);

            if (categoryInput) categoryInput.classList.remove('is-invalid');
            if (reasonInput) reasonInput.classList.remove('is-invalid');
            if (reasonError) reasonError.hidden = true;

            btnApprove.disabled = true;
            btnApprove.classList.add('is-loading');
            btnApprove.textContent = 'Saving…';
            if (btnReject) btnReject.disabled = true;

            postToEndpoint(verifyUrl, { booking_id: id, status: 'confirmed', note: note }).then(function (res) {
                btnApprove.classList.remove('is-loading');
                btnApprove.textContent = wasPrivateReq ? 'Accept Request' : 'Approve';

                if (!res || res.success === false) {
                    btnApprove.disabled = false;
                    if (btnReject) btnReject.disabled = false;
                    toast((res && res.message) || 'Failed to update status. Please try again.', true);
                    return;
                }

                if (wasPrivateReq) {
                    var reqDisplayId = (bookings[id] && bookings[id].display_id) || id;
                    var isConfirmedPkg = (res.status === 'confirmed' || res.payment_type === 'package');
                    closeModal(receiptModal);
                    toast(
                        reqDisplayId +
                        (isConfirmedPkg
                            ? ' accepted & confirmed via Package Plan'
                            : ' accepted') +
                        (res.booking_code ? ' (' + res.booking_code + ')' : '') +
                        (isConfirmedPkg ? '.' : '. Waiting for customer payment.')
                    );
                    syncBookingPage(true);
                    return;
                }

                setBookingStatus(id, 'confirmed', note);
                render();
                closeModal(receiptModal);
                toast(bookings[id].display_id + ' payment approved.');
                syncBookingPage(true);
            });
        });
    }

    if (btnReject) {
        btnReject.addEventListener('click', function () {
            if (!activeId || btnReject.disabled) return;
            var id = activeId;
            var category = categoryInput ? categoryInput.value.trim() : '';
            var reason = reasonInput ? reasonInput.value.trim() : '';
            var wasPrivateReq = isPrivateRequestItem(bookings[id]);
            var expectedTarget = wasPrivateReq ? 'request' : 'payment';
            var isValidCategory = REJECTION_CATEGORIES.some(function (opt) {
                return opt.value === category && opt.target === expectedTarget;
            });

            if (!category || !isValidCategory) {
                if (categoryInput) {
                    categoryInput.classList.add('is-invalid');
                    categoryInput.focus();
                }
                if (reasonError) {
                    reasonError.textContent = 'Please select a rejection category before rejecting.';
                    reasonError.hidden = false;
                }
                return;
            }

            if (categoryInput) categoryInput.classList.remove('is-invalid');
            if (reasonInput) reasonInput.classList.remove('is-invalid');
            if (reasonError) reasonError.hidden = true;

            btnReject.disabled = true;
            btnReject.classList.add('is-loading');
            btnReject.textContent = 'Rejecting…';
            if (btnApprove) btnApprove.disabled = true;

            postToEndpoint(verifyUrl, {
                booking_id: id,
                status: 'rejected',
                rejection_category: category,
                note: reason
            }).then(function (res) {
                btnReject.classList.remove('is-loading');
                btnReject.textContent = 'Reject';

                if (!res || res.success === false) {
                    btnReject.disabled = false;
                    if (btnApprove) btnApprove.disabled = false;
                    toast((res && res.message) || 'Failed to reject. Please try again.', true);
                    return;
                }

                if (bookings[id]) {
                    bookings[id].rejection_reason = category;
                    bookings[id].rejection_category = category;
                }
                setBookingStatus(id, 'rejected', reason);
                render();
                closeModal(receiptModal);
                toast(bookings[id].display_id + (wasPrivateReq ? ' private request rejected.' : ' payment rejected.'));
                syncBookingPage(true);
            });
        });
    }

    var detailModal = $('detailModal');
    var detailStatus = $('detailStatus');
    var detailClassType = $('detailClassType');

    function openDetailModal(id, trigger) {
        var item = bookings[id];
        if (!item || !detailModal) return;

        fillFields(detailModal, item);
        if (detailClassType) {
            detailClassType.innerHTML = renderClassTypeCell(item);
        }
        if (detailStatus) {
            detailStatus.className = 'status-badge status-badge--static status-badge--' + item.status;
            detailStatus.textContent = statusLabels[item.status] || item.status;
        }
        openModal(detailModal, trigger);
    }

    function deleteBooking(id, trigger) {
        var item = bookings[id];
        if (!item) return;
        if (!window.confirm('Delete booking ' + item.display_id + ' (' + item.name + ')? This cannot be undone.')) return;

        trigger.disabled = true;
        postToEndpoint(deleteUrl, { booking_id: id }).then(function (res) {
            trigger.disabled = false;
            if (!res || res.success === false) {
                toast((res && res.message) || 'Failed to delete the booking. Please try again.', true);
                return;
            }
            var row = tbody ? tbody.querySelector('tr[data-id="' + id + '"]') : null;
            if (row) row.remove();
            delete bookings[id];
            bookingOrder = getSortedBookingIds(bookings);
            rebuildTableRows();
            render();
            toast(item.display_id + ' deleted.');
            syncBookingPage(true);
        });
    }

    if (tbody) {
        tbody.addEventListener('click', function (e) {
            var receiptBtn = e.target.closest('.js-open-receipt');
            if (receiptBtn) { openReceiptModal(receiptBtn.getAttribute('data-id'), receiptBtn); return; }

            var viewBtn = e.target.closest('.js-view-detail');
            if (viewBtn) { openDetailModal(viewBtn.getAttribute('data-id'), viewBtn); return; }

            var delBtn = e.target.closest('.js-delete');
            if (delBtn) { deleteBooking(delBtn.getAttribute('data-id'), delBtn); }
        });
    }

    function rebuildTableRows() {
        if (!tbody) return;
        allRows().forEach(function (r) { r.remove(); });

        var fragment = document.createDocumentFragment();
        getSortedBookingIds(bookings).forEach(function (id) {
            var b = bookings[id];
            var tr = document.createElement('tr');
            tr.setAttribute('data-id', b.id);
            tr.setAttribute('data-name', (b.name || '').toLowerCase());
            tr.setAttribute('data-date', b.date_iso || '');
            tr.setAttribute('data-status', b.status || '');

            var badgeLabel = statusLabels[b.status] || b.status;
            tr.innerHTML =
                '<td>' + escapeHtml(b.display_id || b.id) + '</td>' +
                '<td>' + escapeHtml(b.name) + '</td>' +
                '<td>' + escapeHtml(b.class_name) + '<br>' + escapeHtml(b.level) + '</td>' +
                '<td class="js-class-type-cell">' + renderClassTypeCell(b) + '</td>' +
                '<td>' + renderDateCell(b) + '</td>' +
                '<td>' + escapeHtml(b.medical) + '</td>' +
                '<td><button type="button" class="status-badge status-badge--' + escapeHtml(b.status) + ' js-open-receipt" data-id="' + escapeHtml(b.id) + '" aria-haspopup="dialog">' + escapeHtml(badgeLabel) + '</button></td>' +
                '<td><div class="row-actions">' +
                '<button type="button" class="icon-btn js-view-detail" data-id="' + escapeHtml(b.id) + '" aria-haspopup="dialog" title="View detail"><i class="ph-fill ph-eye" style="font-size: 24px;"></i></button>' +
                '<button type="button" class="icon-btn js-delete" data-id="' + escapeHtml(b.id) + '" title="Delete"><i class="ph-fill ph-trash" style="font-size: 23px;"></i></button>' +
                '</div></td>';

            fragment.appendChild(tr);
        });

        tbody.insertBefore(fragment, emptyRow);
    }

    var lastSnapshot = JSON.stringify({
        booking_kpi: DATA.booking_kpi || {},
        bookings: DATA.bookings || {}
    });

    function syncBookingPage(force) {
        if (!fetchUrl) return;
        if (!force && (document.hidden || openOverlay)) return;

        fetch(fetchUrl, { credentials: 'same-origin' })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (fresh) {
                if (!fresh || !fresh.bookings) return;

                var snapshot = JSON.stringify({
                    booking_kpi: fresh.booking_kpi || {},
                    bookings: fresh.bookings || {}
                });
                if (!force && snapshot === lastSnapshot) return;
                lastSnapshot = snapshot;

                if (fresh.statusLabels) {
                    statusLabels = fresh.statusLabels;
                }

                if (fresh.booking_kpi) {
                    Object.keys(fresh.booking_kpi).forEach(function (key) {
                        var card = root.querySelector('[data-booking-kpi="' + key + '"]');
                        if (!card) return;
                        var info = fresh.booking_kpi[key];
                        var valEl = card.querySelector('.stat-card__value');
                        var trendEl = card.querySelector('.stat-card__trend');
                        var iconEl = trendEl ? trendEl.querySelector('i') : null;
                        var pctEl = trendEl ? trendEl.querySelector('strong') : null;

                        if (valEl) valEl.textContent = info.value;
                        if (pctEl) pctEl.textContent = info.pct;
                        if (trendEl) {
                            trendEl.classList.remove('stat-card__trend--up', 'stat-card__trend--down');
                            trendEl.classList.add('stat-card__trend--' + info.dir);
                        }
                        if (iconEl) {
                            iconEl.className = 'ph ph-trend-' + info.dir;
                        }
                    });
                }

                bookings = fresh.bookings;
                bookingOrder = getSortedBookingIds(bookings);
                rebuildTableRows();
                render();
            })
            .catch(function (err) {
                console.warn('[booking-management.js] Auto-update gagal:', err);
            });
    }

    if (fetchUrl) {
        setInterval(function () { syncBookingPage(false); }, 8000);
    }

    rebuildTableRows();
    render();
})();