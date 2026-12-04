/**
 * ColdAisle — shared front-end helpers
 */
(function () {
  'use strict';

  const csrf = (window.ColdAisle && window.ColdAisle.csrf) ||
    (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  const baseUrl = (window.ColdAisle && window.ColdAisle.baseUrl) || '';

  const api = Object.assign(window.ColdAisle || {}, {
    csrf,
    baseUrl,

    api: async function (path, options = {}) {
      const headers = Object.assign({
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-Token': csrf,
      }, options.headers || {});

      // IIS sometimes blocks PUT/DELETE; allow callers to send POST + override
      let method = (options.method || 'GET').toUpperCase();
      if ((method === 'PUT' || method === 'PATCH' || method === 'DELETE') && options.forcePostOverride) {
        headers['X-HTTP-Method-Override'] = method;
        method = 'POST';
      }

      const opts = Object.assign({}, options, {
        method: method,
        headers: headers,
        credentials: 'same-origin',
      });
      delete opts.forcePostOverride;
      const timeoutMs = typeof opts.timeoutMs === 'number' ? opts.timeoutMs : 0;
      delete opts.timeoutMs;

      // Optional client timeout (SNMP poll / long ops) — aborts fetch so UI never hangs forever
      let abortTimer = null;
      let localController = null;
      if (timeoutMs > 0 && !opts.signal && typeof AbortController !== 'undefined') {
        localController = new AbortController();
        opts.signal = localController.signal;
        abortTimer = setTimeout(function () {
          try { localController.abort(); } catch (e) { /* ignore */ }
        }, timeoutMs);
      }

      if (opts.body && typeof opts.body === 'object' && !(opts.body instanceof FormData)) {
        opts.body = JSON.stringify(opts.body);
      }

      const url = path.startsWith('http') ? path : (baseUrl.replace(/\/$/, '') + '/' + path.replace(/^\//, ''));
      let res;
      try {
        res = await fetch(url, opts);
      } catch (fetchErr) {
        if (abortTimer) clearTimeout(abortTimer);
        const aborted = (fetchErr && fetchErr.name === 'AbortError')
          || (localController && localController.signal && localController.signal.aborted)
          || /abort/i.test(String((fetchErr && fetchErr.message) || ''));
        if (aborted) {
          const err = new Error('SNMP poll timed out waiting for the server. The device may be slow or unreachable — try again, or check network/firewall to UDP/161.');
          err.status = 0;
          err.timeout = true;
          err.aborted = true;
          throw err;
        }
        throw fetchErr;
      }
      if (abortTimer) clearTimeout(abortTimer);
      const text = await res.text();
      let data;
      try { data = text ? JSON.parse(text) : {}; } catch (e) { data = { raw: text }; }
      if (!res.ok) {
        let msg = (data && data.error) || '';
        // IIS often returns HTML "Internal Server Error" with no JSON body
        if (!msg && data && data.raw) {
          const raw = String(data.raw).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
          msg = raw.slice(0, 240) || res.statusText || 'Request failed';
        }
        if (!msg) {
          msg = res.statusText || ('HTTP ' + res.status);
        }
        if (res.status === 500 && (!data || !data.error)) {
          // Blank / HTML 500s are often PHP timeouts on long SNMP polls
          if (!text || /internal server error|maximum execution|timed? ?out/i.test(String(text))) {
            msg = 'Server timed out or failed during SNMP poll (HTTP 500). Try again; if it persists, check storage/logs/app.log.';
          } else {
            msg += ' — check storage/logs/app.log and snmp_discover_last.txt on the server';
          }
        }
        if (res.status === 504 || res.status === 408) {
          msg = msg || 'SNMP poll timed out.';
        }
        const err = new Error(msg);
        err.status = res.status;
        err.data = data;
        err.timeout = res.status === 504 || res.status === 408
          || /timed? ?out/i.test(msg);
        throw err;
      }
      return data;
    },

    toast: function (message, type, opts) {
      type = type || 'info';
      opts = opts || {};
      const cleared = !!(opts.cleared || opts.is_cleared);
      if (cleared && (type === 'error' || type === 'warning' || type === 'danger')) {
        type = 'success';
      }
      let host = document.getElementById('toast-host');
      if (!host) {
        host = document.createElement('div');
        host.id = 'toast-host';
        host.setAttribute('aria-live', 'polite');
        document.body.appendChild(host);
      }
      const el = document.createElement('div');
      el.className = 'ca-toast ca-toast-' + type + (cleared ? ' ca-toast-cleared' : '');
      el.setAttribute('role', 'status');

      let marker;
      if (cleared) {
        marker = document.createElement('span');
        marker.className = 'ca-toast-check';
        marker.setAttribute('aria-label', 'Cleared');
        marker.title = 'Cleared';
        marker.textContent = '✓';
      } else {
        marker = document.createElement('span');
        marker.className = 'health-pulse health-pulse-' + (
          type === 'success' ? 'ok' :
          type === 'warning' ? 'warn' :
          (type === 'error' || type === 'danger') ? 'crit' : 'info'
        );
        marker.setAttribute('aria-hidden', 'true');
      }

      const body = document.createElement('div');
      body.style.flex = '1';
      body.style.minWidth = '0';
      if (opts.title) {
        const t = document.createElement('div');
        t.className = 'ca-toast-title';
        t.textContent = opts.title;
        if (cleared) {
          const badge = document.createElement('span');
          badge.className = 'ca-toast-cleared-badge';
          badge.textContent = 'Cleared';
          t.appendChild(document.createTextNode(' '));
          t.appendChild(badge);
        }
        body.appendChild(t);
      }
      const m = document.createElement('p');
      m.className = opts.title ? 'ca-toast-msg' : 'ca-toast-title';
      m.style.margin = opts.title ? '' : '0';
      m.textContent = message || '';
      body.appendChild(m);

      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'ca-toast-close';
      close.setAttribute('aria-label', 'Dismiss');
      close.innerHTML = '×';
      const dismiss = function () {
        el.classList.add('ca-toast-out');
        setTimeout(function () { el.remove(); }, 240);
      };
      close.addEventListener('click', dismiss);

      el.appendChild(marker);
      el.appendChild(body);
      el.appendChild(close);
      host.appendChild(el);

      const ms = typeof opts.duration === 'number' ? opts.duration : 5200;
      if (ms > 0) {
        setTimeout(dismiss, ms);
      }
      return el;
    },

    /**
     * Poll notifications API and surface new items as live toasts.
     * Uses sessionStorage so a refresh does not re-toast the same IDs.
     */
    initLiveToasts: function () {
      if (window.__caLiveToastsStarted) return;
      window.__caLiveToastsStarted = true;
      const storageKey = 'ca_notif_max_id';
      let sinceId = 0;
      try {
        sinceId = parseInt(sessionStorage.getItem(storageKey) || '0', 10) || 0;
      } catch (e) { sinceId = 0; }

      const seen = Object.create(null);
      let first = true;
      const intervalMs = 25000;

      const tick = async function () {
        try {
          const q = first && sinceId === 0
            ? 'api/notifications.php?limit=8'
            : ('api/notifications.php?since_id=' + encodeURIComponent(String(sinceId)) + '&limit=20');
          const data = await api.api(q);
          if (!data || !data.ok) return;

          const unread = typeof data.unread === 'number' ? data.unread : 0;
          const counts = document.querySelectorAll('.notif-bell-count');
          if (counts.length) {
            document.querySelectorAll('.notif-bell').forEach(function (bell) {
              bell.setAttribute('aria-label', unread > 0
                ? ('Notifications, ' + unread + ' unread')
                : 'Notifications');
            });
            counts.forEach(function (badge) {
              if (unread > 0) {
                badge.textContent = String(unread);
                badge.hidden = false;
              } else {
                badge.textContent = '';
                badge.hidden = true;
              }
            });
          } else if (unread > 0) {
            const actions = document.querySelector('.topbar-actions');
            if (actions && !actions.querySelector('.notif-bell')) {
              const a = document.createElement('a');
              a.className = 'notif-bell';
              a.href = (api.baseUrl || '').replace(/\/$/, '') + '/pages/notifications.php';
              a.title = 'Notifications';
              a.setAttribute('aria-label', 'Notifications, ' + unread + ' unread');
              const badge = document.createElement('span');
              badge.className = 'notif-bell-count';
              badge.textContent = String(unread);
              a.appendChild(badge);
              actions.appendChild(a);
            }
          }

          const items = Array.isArray(data.items) ? data.items : [];
          // First paint with no prior max: set watermark without toasting old backlog
          if (first && sinceId === 0) {
            let max = 0;
            items.forEach(function (it) {
              if (it.id > max) max = it.id;
            });
            // Also respect API max_id if higher
            if ((data.max_id || 0) > max) max = data.max_id;
            sinceId = max;
            try { sessionStorage.setItem(storageKey, String(sinceId)); } catch (e2) {}
            first = false;
            return;
          }
          first = false;

          items.forEach(function (it) {
            if (!it || !it.id || seen[it.id]) return;
            seen[it.id] = true;
            if (it.id <= sinceId) return;
            sinceId = Math.max(sinceId, it.id);
            const msg = it.message || '';
            api.toast(msg || it.title || 'Notification', it.toast_type || 'info', {
              title: it.title || 'Alert',
              duration: 7000,
              cleared: !!(it.is_cleared || it.alert_state === 'cleared'),
            });
          });
          if ((data.max_id || 0) > sinceId) {
            sinceId = data.max_id;
          }
          try { sessionStorage.setItem(storageKey, String(sinceId)); } catch (e3) {}
        } catch (err) {
          // silent — user may lack permission or be offline
        }
      };

      // Delay first poll so page interactive work wins
      setTimeout(tick, 4000);
      setInterval(tick, intervalMs);
    },

    /**
     * Searchable timezone combobox (see includes/timezone_field.php).
     * Call again after injecting new HTML.
     */
    initTimezoneComboboxes: function (root) {
      initTimezoneComboboxes(root || document);
    },

    /**
     * Open/close page modals (id of .modal-overlay / .app-modal / .modal element).
     * Markup: button[data-modal-open="elementId"], [data-modal-close] inside modal.
     */
    openModal: function (id) {
      var el = typeof id === 'string' ? document.getElementById(id) : id;
      if (!el) return;
      el.hidden = false;
      el.removeAttribute('hidden');
      el.style.display = 'flex';
      document.body.classList.add('modal-open');
    },
    closeModal: function (el) {
      if (!el) return;
      if (typeof el === 'string') {
        el = document.getElementById(el);
      }
      if (!el) return;
      el.hidden = true;
      el.setAttribute('hidden', '');
      el.style.display = 'none';
      // Keep body lock if another modal is still open
      var anyOpen = document.querySelector(
        '.modal-overlay:not([hidden]), .app-modal:not([hidden]), .modal:not([hidden])'
      );
      if (!anyOpen) {
        document.body.classList.remove('modal-open');
      }
    },
    /**
     * Full-screen activity overlay for Settings → Updates (GitHub zip → this site).
     */
    showUpdateOverlay: function (opts) {
      opts = opts || {};
      const version = opts.version ? String(opts.version) : '';
      const tips = opts.tips || [
        'Creating a recovery backup…',
        'Downloading v' + (version || 'the release') + ' from GitHub…',
        'Unpacking the release zip…',
        'Applying files on this site…',
        'Almost done — keep this tab open…',
      ];
      let overlay = document.getElementById('caAppUpdateModal');
      if (!overlay) {
        overlay = document.createElement('div');
        overlay.id = 'caAppUpdateModal';
        overlay.className = 'modal-overlay modal-overlay-glass ca-upd-overlay';
        overlay.hidden = true;
        overlay.innerHTML =
          '<div class="modal-panel modal-panel-glass ca-upd-panel" role="dialog" aria-modal="true" aria-labelledby="caAppUpdateTitle">'
          + '  <div class="modal-header"><h2 id="caAppUpdateTitle">Updating ColdAisle</h2></div>'
          + '  <div class="modal-body ca-upd-body">'
          + '    <div class="ca-upd-anim ca-upd-anim-running" aria-hidden="true">'
          + '      <div class="ca-upd-node">'
          + '        <div class="ca-upd-gh"><span>GH</span></div>'
          + '        <span class="ca-upd-node-label">GitHub</span>'
          + '      </div>'
          + '      <div class="ca-upd-lane">'
          + '        <span class="ca-upd-pkt ca-upd-pkt-1">zip</span>'
          + '        <span class="ca-upd-pkt ca-upd-pkt-2">PHP</span>'
          + '        <span class="ca-upd-pkt ca-upd-pkt-3">CSS</span>'
          + '        <span class="ca-upd-pkt ca-upd-pkt-4">SQL</span>'
          + '      </div>'
          + '      <div class="ca-upd-node">'
          + '        <div class="ca-upd-app"><span class="ca-upd-ring"></span><span class="ca-upd-core">CA</span></div>'
          + '        <span class="ca-upd-node-label">This site</span>'
          + '      </div>'
          + '    </div>'
          + '    <p class="ca-upd-status" id="caAppUpdateStatus" aria-live="polite">Updating…</p>'
          + '    <p class="ca-upd-detail text-muted" id="caAppUpdateDetail"></p>'
          + '  </div>'
          + '</div>';
        document.body.appendChild(overlay);
      }
      const statusEl = document.getElementById('caAppUpdateStatus');
      const detailEl = document.getElementById('caAppUpdateDetail');
      const titleEl = document.getElementById('caAppUpdateTitle');
      if (titleEl) {
        titleEl.textContent = version ? ('Updating to v' + version) : 'Updating ColdAisle';
      }
      if (detailEl) {
        detailEl.textContent = 'Backup and file copy run outside IIS. A large database can take several minutes. Do not close this tab.';
      }
      let tipIdx = 0;
      if (statusEl) statusEl.textContent = tips[0];
      if (overlay._updTip) clearInterval(overlay._updTip);
      overlay._updTip = setInterval(function () {
        tipIdx = (tipIdx + 1) % tips.length;
        if (statusEl) statusEl.textContent = tips[tipIdx];
      }, 2400);
      overlay.hidden = false;
      document.body.classList.add('modal-open');
    },
    /**
     * Animated SNMP poll overlay (device ↔ ColdAisle GET packets).
     * Usage:
     *   ColdAisle.runSnmpPoll({
     *     title: 'Poll PDU', name: 'RA-R1', host: '10.0.0.1',
     *     request: function () { return ColdAisle.api('api/snmp_pdu.php', { method:'POST', body:{...}, timeoutMs: 55000 }); },
     *     onSuccess: function (data) { location.reload(); }
     *   });
     */
    runSnmpPoll: function (opts) {
      opts = opts || {};
      const self = api;
      const title = opts.title || 'SNMP poll';
      const name = opts.name || '';
      const host = opts.host || '';
      const timeoutMs = typeof opts.timeoutMs === 'number' ? opts.timeoutMs : 55000;
      const tips = opts.tips || [
        'Opening SNMP session…',
        'GET sysDescr / identity…',
        'Reading power metrics…',
        'Fetching phase voltages & currents…',
        'Packaging results…',
      ];

      let overlay = document.getElementById('caSnmpPollModal');
      if (!overlay) {
        overlay = document.createElement('div');
        overlay.id = 'caSnmpPollModal';
        overlay.className = 'modal-overlay modal-overlay-glass spoll-overlay';
        overlay.hidden = true;
        overlay.innerHTML =
          '<div class="modal-panel modal-panel-glass spoll-panel" role="dialog" aria-modal="true" aria-labelledby="caSnmpPollTitle">'
          + '  <div class="modal-header">'
          + '    <h2 id="caSnmpPollTitle">SNMP poll</h2>'
          + '    <button type="button" class="modal-close" id="caSnmpPollClose" aria-label="Close" hidden>&times;</button>'
          + '  </div>'
          + '  <div class="modal-body spoll-body">'
          + '    <div class="spoll-anim" id="caSnmpPollAnim" aria-hidden="true">'
          + '      <div class="spoll-node spoll-node-device">'
          + '        <div class="spoll-device">'
          + '          <span class="spoll-led spoll-led-1"></span>'
          + '          <span class="spoll-led spoll-led-2"></span>'
          + '          <span class="spoll-led spoll-led-3"></span>'
          + '          <div class="spoll-antenna"><i></i><i></i><i></i></div>'
          + '        </div>'
          + '        <span class="spoll-node-label" id="caSnmpPollDeviceLabel">Device</span>'
          + '      </div>'
          + '      <div class="spoll-lane" aria-hidden="true">'
          + '        <span class="spoll-pkt spoll-pkt-1">GET</span>'
          + '        <span class="spoll-pkt spoll-pkt-2">.1.3.6</span>'
          + '        <span class="spoll-pkt spoll-pkt-3">kW</span>'
          + '        <span class="spoll-pkt spoll-pkt-4">A</span>'
          + '        <span class="spoll-pkt spoll-pkt-5">V</span>'
          + '      </div>'
          + '      <div class="spoll-node spoll-node-app">'
          + '        <div class="spoll-app">'
          + '          <span class="spoll-app-ring"></span>'
          + '          <span class="spoll-app-core">CA</span>'
          + '        </div>'
          + '        <span class="spoll-node-label">ColdAisle</span>'
          + '      </div>'
          + '    </div>'
          + '    <p class="spoll-status" id="caSnmpPollStatus" aria-live="polite">Polling…</p>'
          + '    <p class="spoll-detail text-muted" id="caSnmpPollDetail"></p>'
          + '  </div>'
          + '  <div class="modal-footer" id="caSnmpPollFooter" hidden>'
          + '    <button type="button" class="btn btn-primary" id="caSnmpPollDone">Close</button>'
          + '  </div>'
          + '</div>';
        document.body.appendChild(overlay);
      }

      const titleEl = document.getElementById('caSnmpPollTitle');
      const statusEl = document.getElementById('caSnmpPollStatus');
      const detailEl = document.getElementById('caSnmpPollDetail');
      const footerEl = document.getElementById('caSnmpPollFooter');
      const closeBtn = document.getElementById('caSnmpPollClose');
      const doneBtn = document.getElementById('caSnmpPollDone');
      const animEl = document.getElementById('caSnmpPollAnim');
      const deviceLabel = document.getElementById('caSnmpPollDeviceLabel');
      const panel = overlay.querySelector('.spoll-panel');

      let tipTimer = null;
      let tipIdx = 0;
      let finished = false;
      let canDismiss = false;

      function setWorkingUi() {
        finished = false;
        canDismiss = false;
        overlay.classList.remove('spoll-state-ok', 'spoll-state-err', 'spoll-state-timeout');
        overlay.classList.add('spoll-state-working');
        if (animEl) animEl.classList.add('spoll-anim-running');
        if (closeBtn) closeBtn.hidden = true;
        if (footerEl) footerEl.hidden = true;
        if (statusEl) statusEl.textContent = tips[0] || 'Polling…';
        if (detailEl) {
          const bits = [];
          if (name) bits.push(name);
          if (host) bits.push(host);
          detailEl.textContent = bits.length ? bits.join(' · ') + ' · UDP/161' : 'UDP/161';
        }
        if (deviceLabel) deviceLabel.textContent = name || host || 'Device';
        if (titleEl) titleEl.textContent = title;
        tipIdx = 0;
        if (tipTimer) clearInterval(tipTimer);
        tipTimer = setInterval(function () {
          if (finished || !statusEl) return;
          tipIdx = (tipIdx + 1) % tips.length;
          statusEl.textContent = tips[tipIdx];
        }, 2200);
      }

      function setDoneUi(kind, message, detail) {
        finished = true;
        canDismiss = true;
        if (tipTimer) { clearInterval(tipTimer); tipTimer = null; }
        overlay.classList.remove('spoll-state-working', 'spoll-state-ok', 'spoll-state-err', 'spoll-state-timeout');
        overlay.classList.add(
          kind === 'ok' ? 'spoll-state-ok'
            : kind === 'timeout' ? 'spoll-state-timeout'
              : 'spoll-state-err'
        );
        if (animEl) animEl.classList.remove('spoll-anim-running');
        if (statusEl) statusEl.textContent = message || (kind === 'ok' ? 'Poll complete' : 'Poll failed');
        if (detailEl && detail) detailEl.textContent = detail;
        if (closeBtn) closeBtn.hidden = false;
        if (footerEl) footerEl.hidden = false;
      }

      function close() {
        if (!canDismiss && !finished) return;
        if (tipTimer) { clearInterval(tipTimer); tipTimer = null; }
        overlay.hidden = true;
        document.body.classList.remove('modal-open');
      }

      function open() {
        setWorkingUi();
        overlay.hidden = false;
        document.body.classList.add('modal-open');
      }

      if (closeBtn && !closeBtn._spollBound) {
        closeBtn._spollBound = true;
        closeBtn.addEventListener('click', close);
      }
      if (doneBtn && !doneBtn._spollBound) {
        doneBtn._spollBound = true;
        doneBtn.addEventListener('click', close);
      }
      if (!overlay._spollBound) {
        overlay._spollBound = true;
        overlay.addEventListener('click', function (e) {
          if (e.target === overlay && canDismiss) close();
        });
        document.addEventListener('keydown', function (e) {
          if (e.key === 'Escape' && overlay && !overlay.hidden && canDismiss) close();
        });
      }
      // Prevent accidental dismiss of panel clicks
      if (panel && !panel._spollBound) {
        panel._spollBound = true;
        panel.addEventListener('click', function (e) { e.stopPropagation(); });
      }

      open();

      const req = typeof opts.request === 'function'
        ? opts.request
        : function () {
          return Promise.reject(new Error('No poll request configured'));
        };

      // Prefer caller's timeoutMs on the request helper; also wrap with our default
      return Promise.resolve()
        .then(function () {
          return req({ timeoutMs: timeoutMs });
        })
        .then(function (data) {
          const msg = (data && data.message) || 'Poll complete';
          setDoneUi('ok', 'Poll complete', msg);
          if (typeof opts.onSuccess === 'function') {
            try { opts.onSuccess(data, { close: close }); } catch (e) { /* ignore */ }
          } else {
            // Default: brief pause so the success state is visible, then reload
            setTimeout(function () {
              if (opts.reload !== false) {
                location.reload();
              } else {
                close();
              }
            }, opts.reloadDelayMs != null ? opts.reloadDelayMs : 900);
          }
          return data;
        })
        .catch(function (err) {
          const timedOut = !!(err && (err.timeout || err.aborted || err.name === 'AbortError'));
          const msg = timedOut
            ? 'SNMP poll timed out'
            : ((err && err.message) || 'Poll failed');
          const detail = timedOut
            ? 'No response within ' + Math.round(timeoutMs / 1000)
              + 's. The agent may be slow, blocked, or offline. You can close this window and try again.'
            : String((err && err.message) || 'Unexpected error');
          setDoneUi(timedOut ? 'timeout' : 'err', msg, detail);
          if (typeof opts.onError === 'function') {
            try { opts.onError(err, { close: close, timedOut: timedOut }); } catch (e) { /* ignore */ }
          }
          // Re-throw only if caller wants — we already handled UI
          return null;
        });
    },

    initModals: function (root) {
      root = root || document;
      root.querySelectorAll('[data-modal-open], [data-ca-modal-open]').forEach(function (btn) {
        if (btn._caModalBound) return;
        btn._caModalBound = true;
        btn.addEventListener('click', function (e) {
          e.preventDefault();
          var id = btn.getAttribute('data-ca-modal-open') || btn.getAttribute('data-modal-open');
          if (id) {
            // Prefer page-local openers (self-contained modals)
            if (typeof window['caOpen_' + id] === 'function') {
              window['caOpen_' + id]();
              return;
            }
            api.openModal(id);
          }
        });
      });
      root.querySelectorAll('[data-modal-close], [data-ca-modal-close]').forEach(function (btn) {
        if (btn._caModalCloseBound) return;
        btn._caModalCloseBound = true;
        btn.addEventListener('click', function (e) {
          e.preventDefault();
          var mid = btn.getAttribute('data-ca-modal-close');
          if (mid && typeof window['caClose_' + mid] === 'function') {
            window['caClose_' + mid]();
            return;
          }
          var modal = btn.closest('.modal-overlay, .app-modal, .modal');
          api.closeModal(modal);
        });
      });
    },
  });

  window.ColdAisle = api;
  // Legacy aliases during rebrand from WinDCIM
  window.WINDCIM = api;
  window.WinDCIM = api;

  // Global modal open/close for data-modal-open / data-modal-close
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      api.initModals();
    });
  } else {
    api.initModals();
  }

  function getTimezoneList() {
    if (Array.isArray(window.ColdAisleTimezoneList) && window.ColdAisleTimezoneList.length) {
      return window.ColdAisleTimezoneList;
    }
    var dataEl = document.getElementById('ca_timezone_data');
    if (dataEl) {
      try {
        var parsed = JSON.parse(dataEl.textContent || '[]');
        if (Array.isArray(parsed) && parsed.length) {
          window.ColdAisleTimezoneList = parsed;
          return parsed;
        }
      } catch (e) { /* ignore */ }
    }
    // Legacy Settings markup (#tz_data)
    dataEl = document.getElementById('tz_data');
    if (dataEl) {
      try {
        var legacy = JSON.parse(dataEl.textContent || '[]');
        if (Array.isArray(legacy) && legacy.length) {
          window.ColdAisleTimezoneList = legacy;
          return legacy;
        }
      } catch (e2) { /* ignore */ }
    }
    return [];
  }

  function bindTimezoneCombobox(box) {
    if (!box || box.getAttribute('data-tz-bound') === '1') return;
    var input = box.querySelector('input[type="text"], input:not([type])');
    var list = box.querySelector('.tz-combobox-list, ul[role="listbox"]');
    if (!input || !list) return;

    var all = getTimezoneList().slice();
    // Ensure current value is in the list for filtering/display
    var cur = (input.value || '').trim();
    if (cur && all.indexOf(cur) === -1) {
      all.unshift(cur);
    }
    if (!all.length) return;

    box.setAttribute('data-tz-bound', '1');
    var active = -1;
    var maxShow = 80;

    function norm(s) {
      return String(s || '').toLowerCase().replace(/_/g, ' ');
    }

    function filter(q) {
      q = norm(q).trim();
      if (!q) return all.slice(0, maxShow);
      var out = [];
      for (var i = 0; i < all.length && out.length < maxShow; i++) {
        var id = all[i];
        var n = norm(id);
        if (n.indexOf(q) !== -1 || id.toLowerCase().indexOf(q) !== -1) {
          out.push(id);
        }
      }
      return out;
    }

    function positionList() {
      // Fixed so the menu is not clipped by modal overflow
      var rect = input.getBoundingClientRect();
      list.style.position = 'fixed';
      list.style.left = Math.max(4, rect.left) + 'px';
      list.style.top = (rect.bottom + 2) + 'px';
      list.style.width = Math.max(rect.width, 12 * 16) + 'px';
      list.style.right = 'auto';
      list.style.zIndex = '4000';
    }

    function render(items) {
      list.innerHTML = '';
      active = -1;
      if (!items.length) {
        var empty = document.createElement('li');
        empty.className = 'tz-empty';
        empty.textContent = 'No matching timezones';
        list.appendChild(empty);
        return;
      }
      items.forEach(function (id, idx) {
        var li = document.createElement('li');
        li.setAttribute('role', 'option');
        li.setAttribute('data-value', id);
        li.textContent = id.replace(/_/g, ' ');
        li.title = id;
        li.addEventListener('mousedown', function (e) {
          e.preventDefault();
          pick(id);
        });
        li.addEventListener('mouseenter', function () {
          setActive(idx);
        });
        list.appendChild(li);
      });
    }

    function openList() {
      positionList();
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    }

    function closeList() {
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      active = -1;
    }

    function setActive(idx) {
      var items = list.querySelectorAll('li[role="option"]');
      items.forEach(function (el, i) {
        el.setAttribute('aria-selected', i === idx ? 'true' : 'false');
      });
      active = idx;
      if (items[idx]) {
        items[idx].scrollIntoView({ block: 'nearest' });
      }
    }

    function pick(id) {
      input.value = id;
      closeList();
      input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function refresh() {
      render(filter(input.value));
      openList();
      if (list.querySelector('li[role="option"]')) {
        setActive(0);
      }
    }

    input.addEventListener('focus', function () {
      refresh();
    });
    input.addEventListener('input', function () {
      refresh();
    });
    input.addEventListener('keydown', function (e) {
      var items = list.querySelectorAll('li[role="option"]');
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (list.hidden) refresh();
        setActive(Math.min(active + 1, items.length - 1));
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        setActive(Math.max(active - 1, 0));
      } else if (e.key === 'Enter') {
        if (!list.hidden && active >= 0 && items[active]) {
          e.preventDefault();
          pick(items[active].getAttribute('data-value'));
        }
      } else if (e.key === 'Escape') {
        closeList();
      }
    });
    input.addEventListener('blur', function () {
      setTimeout(closeList, 150);
    });

    document.addEventListener('click', function (e) {
      if (!box.contains(e.target) && !list.contains(e.target)) closeList();
    });
    window.addEventListener('resize', function () {
      if (!list.hidden) positionList();
    });
    // Reposition while scrolling containers (modals, main content)
    document.addEventListener('scroll', function () {
      if (!list.hidden) positionList();
    }, true);
  }

  function initTimezoneComboboxes(root) {
    root = root || document;
    var nodes = root.querySelectorAll
      ? root.querySelectorAll('[data-tz-combobox], .tz-combobox')
      : [];
    Array.prototype.forEach.call(nodes, bindTimezoneCombobox);
    // Legacy Settings: single #tz_combobox without data attribute
    var legacy = document.getElementById('tz_combobox');
    if (legacy) bindTimezoneCombobox(legacy);
  }

  /**
   * Dev request timer: fill "Browser …" from Navigation Timing.
   * after HTML ≈ responseEnd → loadEventEnd (images, JS, 3D setup).
   */
  function paintDevRequestTimer() {
    var el = document.getElementById('devRequestTimer');
    if (!el) return;
    var browserEl = el.querySelector('.dev-timer-browser');
    if (!browserEl) return;

    var nav = null;
    if (performance.getEntriesByType) {
      var list = performance.getEntriesByType('navigation');
      if (list && list.length) nav = list[0];
    }

    var ttfb = 0;
    var afterHtml = 0;
    var loadMs = 0;
    var dclMs = 0;

    if (nav && typeof nav.responseEnd === 'number') {
      ttfb = Math.max(0, nav.responseStart || 0);
      var respEnd = nav.responseEnd || 0;
      var loadEnd = nav.loadEventEnd > 0 ? nav.loadEventEnd : performance.now();
      var dclEnd = nav.domContentLoadedEventEnd > 0 ? nav.domContentLoadedEventEnd : loadEnd;
      afterHtml = Math.max(0, loadEnd - respEnd);
      loadMs = loadEnd;
      dclMs = dclEnd;
    } else if (performance.timing) {
      var t = performance.timing;
      var navStart = t.navigationStart || 0;
      ttfb = Math.max(0, (t.responseStart || 0) - navStart);
      var respEnd2 = (t.responseEnd || 0) - navStart;
      var loadEnd2 = (t.loadEventEnd || Date.now()) - navStart;
      afterHtml = Math.max(0, loadEnd2 - respEnd2);
      loadMs = loadEnd2;
      dclMs = Math.max(0, (t.domContentLoadedEventEnd || 0) - navStart);
    } else {
      afterHtml = performance.now();
      loadMs = afterHtml;
    }

    function r(n) { return Math.round(n); }

    browserEl.textContent =
      ' · Browser after-HTML ' + r(afterHtml) + 'ms' +
      ' (TTFB ~' + r(ttfb) + 'ms · DCL ' + r(dclMs) + 'ms · load ' + r(loadMs) + 'ms)';

    // Highlight when browser work dominates after the document arrived
    var sql = parseFloat(el.getAttribute('data-sql-ms') || '0') || 0;
    var php = parseFloat(el.getAttribute('data-php-ms') || '0') || 0;
    var server = parseFloat(el.getAttribute('data-total-ms') || '0') || 0;
    el.classList.remove('dev-timer-hot', 'dev-timer-ok');
    if (afterHtml > server * 1.5 && afterHtml > 400) {
      browserEl.classList.add('dev-timer-hot');
    } else if (sql > php && sql > 200) {
      el.querySelector('.dev-timer-server') &&
        el.querySelector('.dev-timer-server').classList.add('dev-timer-hot');
    } else if (server < 200 && afterHtml < 500) {
      el.classList.add('dev-timer-ok');
    }
  }

  var NAV_GROUP_KEY = 'ca_nav_groups';

  function setNavGroupOpen(group, open) {
    if (!group) return;
    group.classList.toggle('is-open', !!open);
    var btn = group.querySelector('.nav-group-toggle');
    if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  }

  function persistNavGroups() {
    var state = {};
    document.querySelectorAll('[data-nav-group]').forEach(function (g) {
      state[g.getAttribute('data-nav-group')] = g.classList.contains('is-open');
    });
    try { localStorage.setItem(NAV_GROUP_KEY, JSON.stringify(state)); } catch (e) { /* private */ }
  }

  function initNavGroups() {
    var groups = document.querySelectorAll('[data-nav-group]');
    if (!groups.length) return;
    var saved = {};
    try { saved = JSON.parse(localStorage.getItem(NAV_GROUP_KEY) || '{}') || {}; } catch (e) { saved = {}; }
    groups.forEach(function (g) {
      var id = g.getAttribute('data-nav-group');
      var open = g.classList.contains('has-active');
      if (Object.prototype.hasOwnProperty.call(saved, id)) {
        open = !!saved[id] || g.classList.contains('has-active');
      }
      setNavGroupOpen(g, open);
      var btn = g.querySelector('.nav-group-toggle');
      if (!btn) return;
      btn.addEventListener('click', function () {
        setNavGroupOpen(g, !g.classList.contains('is-open'));
        persistNavGroups();
      });
    });
  }

  function revealNavTarget(el) {
    if (!el) return;
    var g = el.closest('[data-nav-group]');
    if (g) setNavGroupOpen(g, true);
  }

  function initHelpDrawer() {
    var drawer = document.getElementById('helpDrawer');
    if (!drawer) return;
    var titleEl = document.getElementById('helpDrawerTitle');
    var bodyEl = document.getElementById('helpDrawerBody');
    var tips = (window.ColdAisle && ColdAisle.helpTips) || {};
    var lastFocus = null;

    function close() {
      drawer.classList.remove('is-open');
      document.querySelectorAll('.help-tip-btn[aria-expanded="true"]').forEach(function (b) {
        b.setAttribute('aria-expanded', 'false');
      });
      window.setTimeout(function () {
        if (!drawer.classList.contains('is-open')) drawer.hidden = true;
      }, 280);
      if (lastFocus && lastFocus.focus) {
        try { lastFocus.focus(); } catch (e) { /* ignore */ }
      }
    }

    function open(id, trigger) {
      var tip = tips[id];
      if (!tip) return;
      lastFocus = trigger || document.activeElement;
      titleEl.textContent = tip.title || 'Help';
      bodyEl.innerHTML = tip.html || '';
      drawer.hidden = false;
      if (trigger) trigger.setAttribute('aria-expanded', 'true');
      requestAnimationFrame(function () {
        drawer.classList.add('is-open');
      });
    }

    document.addEventListener('click', function (e) {
      var btn = e.target.closest('[data-help]');
      if (btn) {
        e.preventDefault();
        var id = btn.getAttribute('data-help');
        if (drawer.classList.contains('is-open') && titleEl.textContent === ((tips[id] && tips[id].title) || 'Help')) {
          close();
        } else {
          open(id, btn);
        }
        return;
      }
      if (e.target.closest('[data-help-close]')) {
        e.preventDefault();
        close();
      }
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && drawer.classList.contains('is-open')) {
        e.preventDefault();
        close();
      }
    });
  }

  window.ColdAisle = window.ColdAisle || {};
  ColdAisle.revealNavTarget = revealNavTarget;

  /**
   * Settings page: collapsible section cards (default collapsed).
   * Expand all / Collapse all; #hash opens a section; remembers open ids in localStorage.
   */
  function initSettingsCollapsible() {
    var root = document.getElementById('settingsSections');
    if (!root) return;

    var STORAGE_KEY = 'coldaisle.settings.openCards';
    var cards = [];

    function slugify(text) {
      return String(text || '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 48) || 'section';
    }

    function loadOpenSet() {
      try {
        var raw = localStorage.getItem(STORAGE_KEY);
        if (!raw) return null; // null = no preference yet (use defaults)
        var arr = JSON.parse(raw);
        if (!Array.isArray(arr)) return null;
        var set = Object.create(null);
        arr.forEach(function (id) { set[id] = true; });
        return set;
      } catch (e) {
        return null;
      }
    }

    function saveOpenSet() {
      try {
        var open = cards.filter(function (c) { return c.open; }).map(function (c) { return c.id; });
        localStorage.setItem(STORAGE_KEY, JSON.stringify(open));
      } catch (e) { /* private mode */ }
    }

    function setOpen(card, open, skipSave) {
      card.open = !!open;
      card.el.classList.toggle('is-collapsed', !card.open);
      card.el.classList.toggle('is-expanded', card.open);
      if (card.btn) {
        card.btn.setAttribute('aria-expanded', card.open ? 'true' : 'false');
      }
      if (card.body) {
        card.body.hidden = !card.open;
      }
      if (!skipSave) saveOpenSet();
    }

    function ensureCardId(el, title) {
      if (el.id) return el.id;
      var base = slugify(title);
      var id = base;
      var n = 2;
      while (document.getElementById(id)) {
        id = base + '-' + n;
        n++;
      }
      el.id = id;
      return id;
    }

    root.querySelectorAll(':scope > .card').forEach(function (el) {
      var header = el.querySelector(':scope > .card-header');
      var body = el.querySelector(':scope > .card-body');
      if (!header || !body) return;

      var h2 = header.querySelector('h2');
      var title = h2 ? h2.textContent.trim() : 'Section';
      var id = ensureCardId(el, title);

      // Build accessible toggle control (keep badges / extra header content)
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'settings-card-toggle';
      btn.setAttribute('aria-expanded', 'false');
      btn.setAttribute('aria-controls', id + '-body');
      body.id = body.id || (id + '-body');

      var chevron = document.createElement('span');
      chevron.className = 'settings-card-chevron';
      chevron.setAttribute('aria-hidden', 'true');

      var label = document.createElement('span');
      label.className = 'settings-card-title';
      if (h2) {
        label.appendChild(h2);
      } else {
        label.textContent = title;
      }

      btn.appendChild(chevron);
      btn.appendChild(label);

      // Move remaining header children (badges, etc.) after the toggle
      var extras = document.createElement('div');
      extras.className = 'settings-card-extras';
      while (header.firstChild) {
        extras.appendChild(header.firstChild);
      }
      header.classList.add('settings-card-head');
      header.appendChild(btn);
      if (extras.childNodes.length) {
        header.appendChild(extras);
      }

      var card = { el: el, body: body, btn: btn, id: id, open: false };
      cards.push(card);

      btn.addEventListener('click', function () {
        setOpen(card, !card.open);
      });
    });

    if (!cards.length) return;

    var CHIP_LABELS = {
      support: 'Support',
      'setup-wizard': 'Wizard',
      'site-tour': 'Tour',
      general: 'General',
      noc: 'NOC',
      diagnostics: 'Diagnostics',
      schema: 'Schema',
      security: 'Security',
      mail: 'Email',
      sdp: 'Ticketing',
      'snmp-schedule': 'SNMP',
      alerts: 'Alerts',
      ldaps: 'LDAPS',
      entra: 'Entra',
      'opendcim-import': 'openDCIM',
      updates: 'Updates',
      backup: 'Backup',
      housekeeping: 'Storage',
      environment: 'Environment',
    };

    function chipLabel(card) {
      var custom = card.el.getAttribute('data-jump');
      if (custom) return custom;
      if (CHIP_LABELS[card.id]) return CHIP_LABELS[card.id];
      var h2 = card.el.querySelector('h2');
      var raw = h2 ? h2.textContent.trim() : card.id;
      return raw.replace(/\s*\(.*$/, '').slice(0, 18);
    }

    var jump = document.getElementById('settingsJump');
    var chipById = Object.create(null);
    if (jump) {
      cards.forEach(function (card) {
        var a = document.createElement('a');
        a.className = 'settings-jump-chip';
        a.href = '#' + card.id;
        a.textContent = chipLabel(card);
        a.dataset.id = card.id;
        a.title = (card.el.querySelector('h2') || {}).textContent || card.id;
        a.addEventListener('click', function (e) {
          e.preventDefault();
          goTo(card.id, false);
        });
        jump.appendChild(a);
        chipById[card.id] = a;
      });
    }

    var skipSpy = false;
    var spyTimer = 0;

    function setActiveChip(id) {
      Object.keys(chipById).forEach(function (k) {
        chipById[k].classList.toggle('is-active', k === id);
      });
      var active = chipById[id];
      if (active && active.scrollIntoView && jump && jump.scrollWidth > jump.clientWidth) {
        active.scrollIntoView({ inline: 'nearest', block: 'nearest' });
      }
    }

    function syncStickyOffset() {
      var topbar = document.querySelector('.topbar');
      var bar = document.getElementById('settingsToolbar');
      var topH = topbar ? topbar.offsetHeight : 56;
      var barH = bar ? bar.offsetHeight : 48;
      document.documentElement.style.setProperty('--settings-sticky-top', topH + 'px');
      document.documentElement.style.setProperty('--settings-scroll-pad', (topH + barH + 10) + 'px');
    }

    function goTo(id, fromHash) {
      var match = cards.filter(function (c) { return c.id === id; })[0];
      if (match) setOpen(match, true);
      setActiveChip(id);
      skipSpy = true;
      if (spyTimer) clearTimeout(spyTimer);
      spyTimer = setTimeout(function () { skipSpy = false; }, 700);
      if (!fromHash && location.hash !== '#' + id) {
        location.hash = id;
        return;
      }
      if (match) {
        match.el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }

    function updateActiveFromScroll() {
      if (skipSpy) return;
      var pad = parseFloat(getComputedStyle(document.documentElement)
        .getPropertyValue('--settings-scroll-pad')) || 120;
      var current = cards[0];
      cards.forEach(function (c) {
        if (c.el.getBoundingClientRect().top <= pad + 8) {
          current = c;
        }
      });
      if (current) setActiveChip(current.id);
    }

    var saved = loadOpenSet();
    var hash = (location.hash || '').replace(/^#/, '');

    cards.forEach(function (card) {
      var shouldOpen = false;
      if (hash && card.id === hash) {
        shouldOpen = true;
      } else if (saved) {
        shouldOpen = !!saved[card.id];
      }
      // Default: all collapsed (saved empty array also stays collapsed)
      setOpen(card, shouldOpen, true);
    });
    saveOpenSet();
    syncStickyOffset();

    if (hash) {
      var match = cards.filter(function (c) { return c.id === hash; })[0];
      if (match) {
        setOpen(match, true);
        setActiveChip(hash);
        setTimeout(function () {
          match.el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
      }
    } else if (cards[0]) {
      setActiveChip(cards[0].id);
    }

    window.addEventListener('hashchange', function () {
      var h = (location.hash || '').replace(/^#/, '');
      if (!h) return;
      goTo(h, true);
    });

    window.addEventListener('scroll', function () {
      updateActiveFromScroll();
    }, { passive: true });
    window.addEventListener('resize', syncStickyOffset);

    var expandAll = document.getElementById('settingsExpandAll');
    var collapseAll = document.getElementById('settingsCollapseAll');
    if (expandAll) {
      expandAll.addEventListener('click', function () {
        cards.forEach(function (c) { setOpen(c, true, true); });
        saveOpenSet();
        syncStickyOffset();
      });
    }
    if (collapseAll) {
      collapseAll.addEventListener('click', function () {
        cards.forEach(function (c) { setOpen(c, false, true); });
        saveOpenSet();
        syncStickyOffset();
      });
    }
  }

  function initPageJump() {
    var nav = document.querySelector('.page-jump');
    if (!nav) return;
    var chips = Array.prototype.slice.call(nav.querySelectorAll('.page-jump-chip[data-jump-id]'));
    if (!chips.length) return;

    var targets = chips.map(function (chip) {
      var id = chip.getAttribute('data-jump-id');
      var el = id ? document.getElementById(id) : null;
      if (el) el.classList.add('page-jump-target');
      return { id: id, chip: chip, el: el };
    }).filter(function (t) { return t.el; });

    var skipSpy = false;
    var spyTimer = 0;

    function setActive(id) {
      chips.forEach(function (c) {
        c.classList.toggle('is-active', c.getAttribute('data-jump-id') === id);
      });
    }

    function syncOffset() {
      var topbar = document.querySelector('.topbar');
      var topH = topbar ? topbar.offsetHeight : 56;
      var barH = nav.offsetHeight || 44;
      document.documentElement.style.setProperty('--page-jump-top', topH + 'px');
      document.documentElement.style.setProperty('--page-jump-height', barH + 'px');
      document.documentElement.style.setProperty('--page-jump-scroll-pad', (topH + barH + 10) + 'px');
    }

    function goTo(id, fromHash) {
      var t = targets.filter(function (x) { return x.id === id; })[0];
      setActive(id);
      skipSpy = true;
      if (spyTimer) clearTimeout(spyTimer);
      spyTimer = setTimeout(function () { skipSpy = false; }, 700);
      if (!fromHash && location.hash !== '#' + id) {
        location.hash = id;
        return;
      }
      if (t && t.el) {
        t.el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }

    function updateFromScroll() {
      if (skipSpy) return;
      var pad = parseFloat(getComputedStyle(document.documentElement)
        .getPropertyValue('--page-jump-scroll-pad')) || 120;
      var current = targets[0];
      targets.forEach(function (t) {
        if (t.el.getBoundingClientRect().top <= pad + 8) {
          current = t;
        }
      });
      if (current) setActive(current.id);
    }

    chips.forEach(function (chip) {
      chip.addEventListener('click', function (e) {
        e.preventDefault();
        goTo(chip.getAttribute('data-jump-id'), false);
      });
    });

    syncOffset();
    var hash = (location.hash || '').replace(/^#/, '');
    if (hash && targets.some(function (t) { return t.id === hash; })) {
      goTo(hash, true);
    } else if (targets[0]) {
      setActive(targets[0].id);
    }

    window.addEventListener('hashchange', function () {
      var h = (location.hash || '').replace(/^#/, '');
      if (h && targets.some(function (t) { return t.id === h; })) {
        goTo(h, true);
      }
    });
    window.addEventListener('scroll', updateFromScroll, { passive: true });
    window.addEventListener('resize', syncOffset);
  }

  function initGlobalSearch() {
    var palette = document.getElementById('globalSearchPalette');
    var input = document.getElementById('globalSearchInput');
    var panel = document.getElementById('globalSearchPanel');
    if (!input || !panel) return;

    var searchUrl = (window.ColdAisle && ColdAisle.searchUrl) || '';
    var timer = null;
    var abort = null;
    var items = [];
    var active = -1;

    function openPalette() {
      if (palette) {
        palette.hidden = false;
        palette.removeAttribute('hidden');
        palette.classList.add('is-open');
        palette.style.setProperty('display', 'flex', 'important');
        document.body.classList.add('gs-palette-open');
      }
      input.focus();
      input.select();
      if (input.value.trim()) run(input.value);
    }

    function isOpen() {
      return !!(palette && palette.classList.contains('is-open') && !palette.hidden);
    }

    function closePanel() {
      panel.hidden = true;
      items = [];
      active = -1;
      if (palette) {
        palette.classList.remove('is-open');
        palette.hidden = true;
        palette.setAttribute('hidden', 'hidden');
        palette.style.setProperty('display', 'none', 'important');
        document.body.classList.remove('gs-palette-open');
      }
    }

    document.querySelectorAll('[data-open-find]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        openPalette();
      });
    });
    if (palette) {
      palette.addEventListener('click', function (e) {
        if (e.target && e.target.getAttribute('data-close-find') !== null) closePanel();
      });
    }

    function setActive(i) {
      active = i;
      var nodes = panel.querySelectorAll('.gs-hit');
      nodes.forEach(function (el, idx) {
        el.classList.toggle('is-active', idx === i);
      });
      if (i >= 0 && nodes[i]) {
        nodes[i].scrollIntoView({ block: 'nearest' });
      }
    }

    function go(href) {
      if (href) window.location.href = href;
    }

    function render(data, q) {
      items = [];
      active = -1;
      var groups = (data && data.groups) || [];
      if (!groups.length) {
        var devicesHref = (window.ColdAisle && ColdAisle.baseUrl ? ColdAisle.baseUrl.replace(/\/$/, '') : '')
          + '/pages/devices.php?q=' + encodeURIComponent(q);
        panel.innerHTML = '<div class="gs-empty">No matches for “' + escapeHtml(q) + '”.'
          + ' <a href="' + escapeHtml(devicesHref) + '">Search devices</a></div>';
        panel.hidden = false;
        return;
      }
      var html = '';
      groups.forEach(function (g) {
        html += '<div class="gs-group"><div class="gs-group-head"><span>'
          + escapeHtml(g.label || '') + '</span>';
        if (g.href) {
          html += '<a href="' + escapeHtml(g.href) + '">See all</a>';
        }
        html += '</div>';
        (g.hits || []).forEach(function (h) {
          items.push(h);
          var idx = items.length - 1;
          html += '<a class="gs-hit" role="option" data-i="' + idx + '" href="'
            + escapeHtml(h.href || '#') + '"><strong>' + escapeHtml(h.title || '')
            + '</strong><span>' + escapeHtml(h.subtitle || '') + '</span></a>';
        });
        html += '</div>';
      });
      panel.innerHTML = html;
      panel.hidden = false;
      panel.querySelectorAll('.gs-hit').forEach(function (el) {
        el.addEventListener('mouseenter', function () {
          setActive(parseInt(el.getAttribute('data-i') || '-1', 10));
        });
      });
    }

    function escapeHtml(s) {
      return String(s).replace(/[&<>"']/g, function (c) {
        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
      });
    }

    function run(q) {
      q = String(q || '').trim();
      if (!q) {
        panel.hidden = true;
        panel.innerHTML = '';
        items = [];
        active = -1;
        return;
      }
      if (!searchUrl) return;
      if (abort) {
        try { abort.abort(); } catch (e) { /* ignore */ }
      }
      abort = (typeof AbortController !== 'undefined') ? new AbortController() : null;
      var url = searchUrl + (searchUrl.indexOf('?') >= 0 ? '&' : '?') + 'q=' + encodeURIComponent(q);
      fetch(url, {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
        signal: abort ? abort.signal : undefined,
      }).then(function (res) { return res.json(); }).then(function (data) {
        if (input.value.trim() !== q) return;
        render(data, q);
      }).catch(function (err) {
        if (err && err.name === 'AbortError') return;
      });
    }

    input.addEventListener('input', function () {
      if (timer) clearTimeout(timer);
      timer = setTimeout(function () { run(input.value); }, 180);
    });
    input.addEventListener('focus', function () {
      if (input.value.trim()) run(input.value);
    });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        closePanel();
        input.blur();
        return;
      }
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (!items.length) return;
        setActive(active < items.length - 1 ? active + 1 : 0);
        return;
      }
      if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (!items.length) return;
        setActive(active > 0 ? active - 1 : items.length - 1);
        return;
      }
      if (e.key === 'Enter') {
        e.preventDefault();
        var q = input.value.trim();
        if (active >= 0 && items[active]) {
          go(items[active].href);
          return;
        }
        if (items.length === 1) {
          go(items[0].href);
          return;
        }
        if (items.length > 1) {
          var firstSee = panel.querySelector('.gs-group-head a');
          if (firstSee && firstSee.getAttribute('href')) {
            go(firstSee.getAttribute('href'));
            return;
          }
          go(items[0].href);
          return;
        }
        var devicesHref = (window.ColdAisle && ColdAisle.baseUrl ? ColdAisle.baseUrl.replace(/\/$/, '') : '')
          + '/pages/devices.php?q=' + encodeURIComponent(q);
        go(devicesHref);
      }
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && isOpen()) {
        e.preventDefault();
        closePanel();
        return;
      }
      var t = e.target;
      var tag = t ? (t.tagName || '').toLowerCase() : '';
      var typing = tag === 'input' || tag === 'textarea' || tag === 'select' || (t && t.isContentEditable);
      if (e.key === 'k' && (e.ctrlKey || e.metaKey) && !e.altKey) {
        e.preventDefault();
        openPalette();
        return;
      }
      if (e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey && !typing) {
        e.preventDefault();
        openPalette();
      }
    });
  }

  /**
   * Collapse a large SNMP Discover candidate table: filter + count, closed by default.
   * @param {HTMLTableSectionElement} tbody
   * @param {Array} candidates
   * @param {{esc?:function, onAdd?:function, cols?:number}} opts
   */
  function renderSnmpCandidates(tbody, candidates, opts) {
    opts = opts || {};
    if (!tbody) return;
    var esc = opts.esc || function (s) {
      return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
      });
    };
    var cols = opts.cols || 5;
    var wrap = tbody.closest('.snmp-candidates') || tbody.closest('details');
    var filter = wrap ? wrap.querySelector('.snmp-cand-filter') : null;
    var countEl = wrap ? wrap.querySelector('.snmp-cand-count') : null;
    var list = candidates || [];
    if (countEl) {
      countEl.textContent = list.length
        ? ('(' + list.length + ' from the walk — optional)')
        : '(none)';
    }
    tbody.innerHTML = '';
    if (!list.length) {
      tbody.innerHTML = '<tr><td colspan="' + cols + '" class="text-muted">No scored candidates</td></tr>';
      return;
    }
    list.forEach(function (c) {
      var tr = document.createElement('tr');
      var nm = c.name || '';
      var hay = (nm + ' ' + (c.oid || '') + ' ' + (c.hint || '') + ' ' + (c.value || '')).toLowerCase();
      tr.setAttribute('data-hay', hay);
      tr.innerHTML =
        '<td style="font-size:.78rem;max-width:14rem;word-break:break-all">' +
          (nm ? '<code title="' + esc(nm) + '">' + esc(nm) + '</code>' : '<span class="text-muted">—</span>') +
        '</td>' +
        '<td><code style="font-size:.78rem">' + esc(c.oid || '') + '</code></td>' +
        '<td>' + esc(c.value != null ? c.value : '') + '</td>' +
        (cols >= 5 ? '<td>' + esc(c.hint || '') + '</td><td>' + esc(c.score != null ? c.score : '') + '</td>' : '') +
        (typeof opts.onAdd === 'function' ? '<td></td>' : '');
      if (typeof opts.onAdd === 'function') {
        var addTd = tr.lastElementChild;
        var addBtn = document.createElement('button');
        addBtn.type = 'button';
        addBtn.className = 'btn btn-ghost btn-sm';
        addBtn.textContent = 'Add field';
        addBtn.addEventListener('click', function (ev) {
          ev.stopPropagation();
          opts.onAdd(c);
        });
        addTd.appendChild(addBtn);
      } else {
        tr.style.cursor = 'pointer';
        tr.title = 'Click to copy OID';
        tr.addEventListener('click', function () {
          if (navigator.clipboard) navigator.clipboard.writeText(c.oid || '');
          if (window.ColdAisle && ColdAisle.toast) ColdAisle.toast('Copied ' + (c.oid || ''), 'info');
        });
      }
      tbody.appendChild(tr);
    });
    function applyFilter() {
      var q = filter && filter.value ? filter.value.toLowerCase().trim() : '';
      var shown = 0;
      tbody.querySelectorAll('tr[data-hay]').forEach(function (tr) {
        var ok = !q || (tr.getAttribute('data-hay') || '').indexOf(q) >= 0;
        tr.hidden = !ok;
        if (ok) shown++;
      });
      if (countEl && list.length) {
        countEl.textContent = q
          ? ('(' + shown + ' of ' + list.length + ')')
          : ('(' + list.length + ' from the walk — optional)');
      }
    }
    if (filter && !filter.dataset.bound) {
      filter.dataset.bound = '1';
      filter.addEventListener('input', applyFilter);
    }
    applyFilter();
  }
  if (window.ColdAisle) {
    window.ColdAisle.renderSnmpCandidates = renderSnmpCandidates;
  }

  function initLiveListFilters() {
    document.querySelectorAll('form.list-search-form[data-live-rows]').forEach(function (form) {
      if (form.dataset.liveBound) return;
      form.dataset.liveBound = '1';
      const input = form.querySelector('input[name="q"], input[type="search"]');
      const rowSel = form.getAttribute('data-live-rows');
      const emptySel = form.getAttribute('data-live-empty');
      const countSel = form.getAttribute('data-live-count');
      if (!input || !rowSel) return;
      const submitBtn = form.querySelector('button[type="submit"]');
      if (submitBtn) submitBtn.hidden = true;
      function apply() {
        const q = (input.value || '').trim().toLowerCase();
        const tokens = q ? q.split(/\s+/).filter(Boolean) : [];
        const rows = document.querySelectorAll(rowSel);
        let shown = 0;
        rows.forEach(function (row) {
          const hay = (row.getAttribute('data-haystack') || row.textContent || '').toLowerCase();
          const ok = tokens.every(function (tok) { return hay.indexOf(tok) !== -1; });
          row.hidden = !ok;
          if (ok) shown++;
        });
        const emptyEl = emptySel ? document.querySelector(emptySel) : null;
        if (emptyEl) {
          emptyEl.hidden = !(tokens.length && shown === 0 && rows.length);
        }
        const countEl = countSel ? document.querySelector(countSel) : null;
        if (countEl) {
          countEl.textContent = tokens.length
            ? ('(' + shown + ' of ' + rows.length + ')')
            : (rows.length ? ('(' + rows.length + ')') : '');
        }
      }
      input.addEventListener('input', apply);
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        apply();
        try {
          const url = new URL(window.location.href);
          const q = (input.value || '').trim();
          if (q) url.searchParams.set('q', q);
          else url.searchParams.delete('q');
          history.replaceState(null, '', url);
        } catch (err) { /* ignore */ }
      });
      apply();
    });
  }

  // Sidebar toggle + timezone widgets
  document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('sidebarToggle');
    const sidebar = document.getElementById('sidebar');
    if (btn) {
      btn.addEventListener('click', function () {
        if (window.innerWidth <= 800 && sidebar) {
          sidebar.classList.toggle('open');
        } else {
          document.body.classList.toggle('sidebar-collapsed');
        }
      });
    }
    initTimezoneComboboxes(document);
    initSettingsCollapsible();
    initNavGroups();
    initHelpDrawer();
    initGlobalSearch();
    initPageJump();
    initLiveListFilters();
    // First paint of browser metrics at DCL; refine on full load
    paintDevRequestTimer();
  });
  window.addEventListener('load', function () {
    paintDevRequestTimer();
  });
})();
