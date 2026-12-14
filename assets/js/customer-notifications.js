(function () {
  'use strict';

  var DISMISSED_KEY = 'sw_dismissed_customer_notifs_v2';
  var POLL_INTERVAL_MS = 30000;

  var scriptEl = document.currentScript;
  var sessionToken = (scriptEl && scriptEl.dataset && scriptEl.dataset.sid) ? scriptEl.dataset.sid : 'default';
  var SESSION_DISMISSED_KEY = 'sw_session_closed_notifs_' + sessionToken;

  var apiUrl = '../assets/api/customer-notifications.php';
  if (scriptEl && scriptEl.src) {
    apiUrl = scriptEl.src.replace(/\/js\/customer-notifications\.js(\?.*)?$/, '/api/customer-notifications.php');
  }

  var dock = null;
  var queue = [];
  var sessionClosedIds = loadSessionClosedMap();
  var countdownTimer = null;

  function loadSessionClosedMap() {
    try {
      return JSON.parse(sessionStorage.getItem(SESSION_DISMISSED_KEY) || '{}') || {};
    } catch (e) {
      return {};
    }
  }

  function saveSessionClosed(id) {
    sessionClosedIds[id] = true;
    try {
      sessionStorage.setItem(SESSION_DISMISSED_KEY, JSON.stringify(sessionClosedIds));
    } catch (e) {}
  }

  function getDismissedMap() {
    try {
      return JSON.parse(localStorage.getItem(DISMISSED_KEY) || '{}') || {};
    } catch (e) {
      return {};
    }
  }

  function markDismissed(id) {
    try {
      var map = getDismissedMap();
      map[id] = Date.now();
      localStorage.setItem(DISMISSED_KEY, JSON.stringify(map));
    } catch (e) {}
  }

  function isCurrentlyOnActionPage(item) {
    var path = window.location.pathname || '';
    var params = new URLSearchParams(window.location.search || '');

    if (item.booking_id && /payment(-private-request)?\.php$/i.test(path)) {
      return String(params.get('id') || '') === String(item.booking_id);
    }

    if (/request-private\.php$/i.test(path) && (item.id || '').indexOf('req_rejected_') === 0) {
      return true;
    }

    return false;
  }

  function escapeHtml(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function pad(n) {
    return n < 10 ? '0' + n : String(n);
  }

  function formatDuration(sec) {
    var s = Math.max(0, Math.floor(sec));
    var h = Math.floor(s / 3600);
    var m = Math.floor((s % 3600) / 60);
    var rem = s % 60;
    return h > 0 ? pad(h) + ':' + pad(m) + ':' + pad(rem) : pad(m) + ':' + pad(rem);
  }

  function getIconHtml(type) {
    if (type === 'approved') {
      return '<i class="ph-fill ph-check-circle" aria-hidden="true"></i>';
    }
    if (type === 'rejected') {
      return '<i class="ph-fill ph-x-circle" aria-hidden="true"></i>';
    }
    if (type === 'expired') {
      return '<i class="ph-fill ph-clock-countdown" aria-hidden="true"></i>';
    }
    return '<i class="ph-fill ph-wallet" aria-hidden="true"></i>';
  }

  function ensureDock() {
    if (dock) return dock;
    dock = document.createElement('div');
    dock.className = 'sw-toast-dock';
    dock.setAttribute('aria-live', 'polite');
    document.body.appendChild(dock);
    return dock;
  }

  function stopCountdown() {
    if (countdownTimer) {
      clearInterval(countdownTimer);
      countdownTimer = null;
    }
  }

  function renderCurrent() {
    stopCountdown();

    if (!queue.length) {
      if (dock) dock.innerHTML = '';
      return;
    }

    var item = queue[0];
    var container = ensureDock();
    var hasDeadline = typeof item.deadlineMs === 'number' && item.deadlineMs > 0;

    function buildMessageHtml(remSeconds) {
      var safeMsg = escapeHtml(item.message || '');
      if (!hasDeadline) return safeMsg;
      var urgentClass = remSeconds <= 300 ? ' is-urgent' : '';
      var timerBadge = '<span class="sw-toast-timer' + urgentClass + '">' + formatDuration(remSeconds) + '</span>';
      return safeMsg.replace('{TIMER}', timerBadge);
    }

    var initialRem = hasDeadline ? Math.max(0, Math.ceil((item.deadlineMs - Date.now()) / 1000)) : 0;
    var counterBadge = queue.length > 1
      ? '<span class="sw-toast-counter">1/' + queue.length + '</span>'
      : '';

    container.innerHTML =
      '<div class="sw-toast-card sw-toast-card--' + escapeHtml(item.type || 'reminder') + '" role="status">' +
        '<div class="sw-toast-icon">' + getIconHtml(item.type) + '</div>' +
        '<div class="sw-toast-body">' +
          '<div class="sw-toast-title-row">' +
            '<p class="sw-toast-title">' + escapeHtml(item.title || '') + '</p>' +
            counterBadge +
          '</div>' +
          '<p class="sw-toast-msg" id="swToastMsg">' + buildMessageHtml(initialRem) + '</p>' +
        '</div>' +
        '<div class="sw-toast-actions">' +
          '<a class="sw-toast-cta" id="swToastCta" href="' + escapeHtml(item.cta_url || '#') + '">' +
            escapeHtml(item.cta_label || 'View') +
          '</a>' +
          '<button type="button" class="sw-toast-close" id="swToastClose" aria-label="Dismiss notification">&times;</button>' +
        '</div>' +
      '</div>';

    var card = container.querySelector('.sw-toast-card');
    requestAnimationFrame(function () {
      if (card) card.classList.add('is-visible');
    });

    var ctaBtn = document.getElementById('swToastCta');
    if (ctaBtn) {
      ctaBtn.addEventListener('click', function () {
        dismissCurrent();
      });
    }

    var closeBtn = document.getElementById('swToastClose');
    if (closeBtn) {
      closeBtn.addEventListener('click', function () {
        dismissCurrent();
      });
    }

    if (hasDeadline) {
      countdownTimer = setInterval(function () {
        var rem = Math.max(0, Math.ceil((item.deadlineMs - Date.now()) / 1000));
        var msgEl = document.getElementById('swToastMsg');
        if (msgEl) {
          msgEl.innerHTML = buildMessageHtml(rem);
        }
        if (rem <= 0) {
          stopCountdown();
          queue.shift();
          renderCurrent();
          fetchNotifications();
        }
      }, 1000);
    }
  }

  function dismissCurrent() {
    if (!queue.length) return;
    var current = queue.shift();

    saveSessionClosed(current.id);

    if (!current.persistent) {
      markDismissed(current.id);
    }

    var card = dock ? dock.querySelector('.sw-toast-card') : null;
    if (card) {
      card.classList.remove('is-visible');
      setTimeout(renderCurrent, 220);
    } else {
      renderCurrent();
    }
  }

  function applyNotifications(list) {
    var dismissed = getDismissedMap();
    var now = Date.now();
    var nextQueue = [];

    (list || []).forEach(function (n) {
      if (!n || !n.id) return;
      if (sessionClosedIds[n.id]) return;
      if (!n.persistent && dismissed[n.id]) return;
      if (isCurrentlyOnActionPage(n)) return;

      var copy = Object.assign({}, n);
      if (typeof n.remaining_seconds === 'number' && n.remaining_seconds > 0) {
        copy.deadlineMs = now + n.remaining_seconds * 1000;
      }
      nextQueue.push(copy);
    });

    var prevTopId = queue.length ? queue[0].id : null;
    var nextTopId = nextQueue.length ? nextQueue[0].id : null;
    queue = nextQueue;

    if (prevTopId !== nextTopId || !dock || !dock.innerHTML) {
      renderCurrent();
    }
  }

  function fetchNotifications() {
    if (!window.fetch) return;
    fetch(apiUrl, {
      method: 'GET',
      headers: { 'Accept': 'application/json' },
      credentials: 'same-origin'
    })
      .then(function (res) {
        return res.ok ? res.json() : { ok: false, notifications: [] };
      })
      .then(function (data) {
        if (data && data.ok) {
          applyNotifications(data.notifications);
        }
      })
      .catch(function () {});
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', fetchNotifications);
  } else {
    fetchNotifications();
  }

  setInterval(function () {
    if (!document.hidden) {
      fetchNotifications();
    }
  }, POLL_INTERVAL_MS);
})();