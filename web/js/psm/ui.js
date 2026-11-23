/* ==========================================================================
   PSM Design System — ui.js
   --------------------------------------------------------------------------
   Shared UI behaviours that replace the copy-pasted page scripts:
     • toast()      — non-blocking feedback (replaces alert() for status)
     • confirm()    — promise-based dialog (replaces window.confirm)
     • dialog()     — generic modal with focus trap + Esc
     • filterTable(), sortTable() — one implementation instead of three
     • tabs()       — ARIA-correct tab strip

   Deliberately NON-INVASIVE: nothing here patches window.alert,
   window.confirm or window.prompt, and nothing auto-binds to existing
   markup. Pages opt in, one call site at a time, so a half-migrated page
   still behaves exactly as before.

   Public API: window.PSM
   ========================================================================== */
(function () {
  'use strict';

  var FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
  var uid = 0;
  function nextId(p) { uid += 1; return p + '-' + uid; }

  /* ---------------------------------------------------------------------
     Utilities
     --------------------------------------------------------------------- */
  function escapeHtml(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function el(tag, attrs, children) {
    var node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        if (k === 'class') { node.className = attrs[k]; }
        else if (k === 'text') { node.textContent = attrs[k]; }
        else if (k === 'html') { node.innerHTML = attrs[k]; }
        else if (k.indexOf('on') === 0 && typeof attrs[k] === 'function') { node.addEventListener(k.slice(2), attrs[k]); }
        else if (attrs[k] != null && attrs[k] !== false) { node.setAttribute(k, attrs[k]); }
      });
    }
    (children || []).forEach(function (c) { if (c) { node.appendChild(c); } });
    return node;
  }

  function onReady(fn) {
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', fn); }
    else { fn(); }
  }

  /* ---------------------------------------------------------------------
     Scroll lock (reference counted — nested dialogs must not unlock early)
     --------------------------------------------------------------------- */
  var lockCount = 0;
  var savedOverflow = '';
  function lockScroll() {
    if (lockCount === 0) {
      savedOverflow = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
    }
    lockCount += 1;
    return function unlock() {
      lockCount = Math.max(0, lockCount - 1);
      if (lockCount === 0) { document.body.style.overflow = savedOverflow; }
    };
  }

  /* ---------------------------------------------------------------------
     Toasts
     --------------------------------------------------------------------- */
  function toastRegion() {
    var region = document.querySelector('.psm-toast-region');
    if (!region) {
      region = el('div', { class: 'psm-toast-region', role: 'status', 'aria-live': 'polite', 'aria-atomic': 'false' });
      document.body.appendChild(region);
    }
    return region;
  }

  var TOAST_TTL = { success: 4000, info: 5000, warning: 7000, danger: 9000 };

  function toast(message, opts) {
    opts = opts || {};
    var type = opts.type || 'info';
    var ttl = typeof opts.ttl === 'number' ? opts.ttl : (TOAST_TTL[type] || 5000);
    var node = el('div', { class: 'psm-toast psm-toast--' + type, role: type === 'danger' ? 'alert' : 'status' });

    var body = el('div', { class: 'psm-toast__body' });
    if (opts.title) { body.appendChild(el('div', { class: 'psm-toast__title', text: opts.title })); }
    body.appendChild(el('div', { class: 'psm-toast__msg', text: message == null ? '' : String(message) }));
    node.appendChild(body);

    var timer = null;
    function dismiss() {
      if (!node.parentNode) { return; }
      if (timer) { clearTimeout(timer); }
      node.classList.add('is-leaving');
      node.addEventListener('animationend', function () { if (node.parentNode) { node.parentNode.removeChild(node); } }, { once: true });
      window.setTimeout(function () { if (node.parentNode) { node.parentNode.removeChild(node); } }, 400);
    }

    var close = el('button', { type: 'button', class: 'psm-toast__close', 'aria-label': 'Dismiss', html: '&times;', onclick: dismiss });
    node.appendChild(close);

    toastRegion().appendChild(node);
    if (ttl > 0) { timer = window.setTimeout(dismiss, ttl); }
    return { el: node, dismiss: dismiss };
  }
  ['success', 'info', 'warning', 'danger'].forEach(function (t) {
    toast[t] = function (msg, opts) { opts = opts || {}; opts.type = t; return toast(msg, opts); };
  });

  /* ---------------------------------------------------------------------
     Dialog
     --------------------------------------------------------------------- */
  var openStack = [];

  function dialog(opts) {
    opts = opts || {};
    var labelledBy = nextId('psm-dialog-title');
    var previouslyFocused = document.activeElement;
    var unlock = lockScroll();

    var backdrop = el('div', { class: 'psm-dialog-backdrop' });
    var box = el('div', {
      class: 'psm-dialog' + (opts.size ? ' psm-dialog--' + opts.size : ''),
      role: 'dialog',
      'aria-modal': 'true',
      'aria-labelledby': opts.title ? labelledBy : null
    });

    var closed = false;
    function close(result) {
      if (closed) { return; }
      closed = true;
      backdrop.classList.remove('is-open');
      document.removeEventListener('keydown', onKey, true);
      window.setTimeout(function () {
        if (backdrop.parentNode) { backdrop.parentNode.removeChild(backdrop); }
        unlock();
        if (previouslyFocused && previouslyFocused.focus) { previouslyFocused.focus(); }
        if (typeof opts.onClose === 'function') { opts.onClose(result); }
      }, 180);
    }

    /* header */
    if (opts.title || opts.icon) {
      var header = el('div', { class: 'psm-dialog__header' });
      if (opts.icon) { header.appendChild(el('div', { class: 'psm-dialog__icon' + (opts.tone ? ' psm-dialog__icon--' + opts.tone : ''), html: opts.icon })); }
      var headText = el('div', { class: 'psm-u-grow' });
      if (opts.title) { headText.appendChild(el('h2', { class: 'psm-dialog__title', id: labelledBy, text: opts.title })); }
      if (opts.subtitle) { headText.appendChild(el('p', { class: 'psm-help', text: opts.subtitle })); }
      header.appendChild(headText);
      header.appendChild(el('button', { type: 'button', class: 'psm-dialog__close', 'aria-label': 'Close', html: '&times;', onclick: function () { close(null); } }));
      box.appendChild(header);
    }

    /* body */
    var bodyNode = el('div', { class: 'psm-dialog__body' + (opts.flushBody ? ' psm-dialog__body--flush' : '') });
    if (opts.body instanceof Node) { bodyNode.appendChild(opts.body); }
    else if (typeof opts.body === 'string') { bodyNode.innerHTML = opts.body; }
    else if (opts.message) { bodyNode.appendChild(el('p', { text: opts.message })); }
    box.appendChild(bodyNode);

    /* footer */
    var buttons = opts.buttons || [];
    if (buttons.length) {
      var footer = el('div', { class: 'psm-dialog__footer' });
      buttons.forEach(function (b) {
        var btn = el('button', {
          type: 'button',
          class: 'psm-btn' + (b.variant ? ' psm-btn--' + b.variant : ''),
          text: b.label
        });
        btn.addEventListener('click', function () {
          if (typeof b.onClick === 'function') {
            if (b.onClick({ dialog: api, close: close }) === false) { return; }
          }
          close(b.value === undefined ? b.label : b.value);
        });
        if (b.id) { btn.id = b.id; }
        footer.appendChild(btn);
      });
      box.appendChild(footer);
    }

    backdrop.appendChild(box);

    function onKey(e) {
      if (e.key === 'Escape' && opts.dismissible !== false) {
        e.stopPropagation();
        close(null);
        return;
      }
      if (e.key === 'Tab') {
        var items = Array.prototype.filter.call(box.querySelectorAll(FOCUSABLE), function (n) { return n.offsetParent !== null || n === document.activeElement; });
        if (!items.length) { return; }
        var first = items[0], last = items[items.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
    }

    if (opts.dismissible !== false) {
      backdrop.addEventListener('mousedown', function (e) { if (e.target === backdrop) { close(null); } });
    }
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(backdrop);
    requestAnimationFrame(function () { backdrop.classList.add('is-open'); });

    var initial = opts.initialFocus
      ? box.querySelector(opts.initialFocus)
      : box.querySelector('[data-autofocus]') || box.querySelector('.psm-dialog__footer .psm-btn--primary') || box.querySelector('.psm-dialog__close');
    if (initial) { window.setTimeout(function () { initial.focus(); }, 60); }

    var api = { el: box, backdrop: backdrop, close: close, body: bodyNode };
    openStack.push(api);
    return api;
  }

  var CONFIRM_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 9v4"/><path d="M12 17h.01"/><circle cx="12" cy="12" r="9"/></svg>';

  /**
   * Promise-based replacement for window.confirm().
   * Resolves true when confirmed, false on cancel/Esc/backdrop.
   */
  function confirm(opts) {
    opts = opts || {};
    var tone = opts.tone || 'danger';
    var title = opts.title || 'Are you sure?';
    var message = opts.message || '';
    var confirmText = opts.confirmText || 'Confirm';
    var cancelText = opts.cancelText || 'Cancel';

    return new Promise(function (resolve) {
      var settled = false;
      function done(v) { if (!settled) { settled = true; resolve(v); } }

      var extra = null;
      if (typeof opts.body === 'string') {
        var holder = el('div');
        holder.innerHTML = opts.body;
        extra = holder;
      }

      var bodyWrap = el('div');
      if (message) { bodyWrap.appendChild(el('p', { text: message })); }
      if (extra) { bodyWrap.appendChild(extra); }

      dialog({
        title: title,
        tone: tone,
        icon: CONFIRM_ICON,
        body: bodyWrap,
        initialFocus: '.psm-dialog__footer .psm-btn--' + (opts.tone === 'danger' ? 'danger' : 'primary'),
        buttons: [
          { label: cancelText, variant: 'ghost', value: false, onClick: function () { done(false); } },
          { label: confirmText, variant: opts.tone === 'danger' ? 'danger' : 'primary', value: true, onClick: function () { done(true); } }
        ],
        onClose: function () { done(false); }
      });
    });
  }

  /* ---------------------------------------------------------------------
     Table helpers — opt-in replacements for the three copy-pasted scripts
     --------------------------------------------------------------------- */

  var ALERT_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 8h.01"/><path d="M11 12h1v4h1"/></svg>';

  /**
   * Promise-based replacement for window.alert().
   * Accepts a string (the message) or { title, message, tone, confirmText }.
   * Resolves true once the user dismisses it.
   */
  function alert(opts) {
    if (typeof opts === 'string') { opts = { message: opts }; }
    opts = opts || {};
    return new Promise(function (resolve) {
      var settled = false;
      function done() { if (!settled) { settled = true; resolve(true); } }
      dialog({
        title: opts.title || 'Notice',
        tone: opts.tone || 'info',
        icon: opts.icon === undefined ? ALERT_ICON : opts.icon,
        body: opts.message,
        initialFocus: '.psm-dialog__footer .psm-btn--primary',
        buttons: [{ label: opts.confirmText || 'OK', variant: 'primary', value: true, onClick: done }],
        onClose: done
      });
    });
  }

  /**
   * Promise-based replacement for window.prompt().
   * Resolves the entered string, or null when cancelled/Esc/backdrop.
   * Options: { title, label, message, value, placeholder, help, type,
   *            confirmText, cancelText, tone }
   */
  function prompt(opts) {
    if (typeof opts === 'string') { opts = { title: opts }; }
    opts = opts || {};
    return new Promise(function (resolve) {
      var settled = false;
      function done(v) { if (!settled) { settled = true; resolve(v); } }

      var inputId = nextId('psm-prompt-input');
      var wrap = el('div');
      if (opts.message) { wrap.appendChild(el('p', { class: 'psm-help', text: opts.message })); }
      var field = el('div', { class: 'psm-field' });
      if (opts.label !== null) { field.appendChild(el('label', { class: 'psm-label', for: inputId, text: opts.label || opts.title || 'Value' })); }
      var input = el('input', {
        class: 'psm-input',
        id: inputId,
        type: opts.type || 'text',
        value: opts.value == null ? '' : String(opts.value),
        placeholder: opts.placeholder || null,
        'data-autofocus': ''
      });
      field.appendChild(input);
      if (opts.help) { field.appendChild(el('p', { class: 'psm-help', text: opts.help })); }
      wrap.appendChild(field);

      var d = dialog({
        title: opts.title || 'Enter a value',
        tone: opts.tone || 'primary',
        icon: opts.icon === undefined ? null : opts.icon,
        body: wrap,
        initialFocus: '#' + inputId,
        buttons: [
          { label: opts.cancelText || 'Cancel', variant: 'ghost', value: null, onClick: function () { done(null); } },
          { label: opts.confirmText || 'Save', variant: 'primary', value: undefined, onClick: function () { done(input.value); } }
        ],
        onClose: function () { done(null); }
      });
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); var v = input.value; d.close(v); done(v); }
      });
    });
  }

  /**
   * Dropdown-based select dialog (replacement for text prompt when choosing from fixed options).
   * Options: { title, label, message, value, options: [{value, label}], help, confirmText, cancelText, tone }
   * Resolves selected value string, or null when cancelled/Esc/backdrop.
   */
  function select(opts) {
    if (typeof opts === 'string') { opts = { title: opts }; }
    opts = opts || {};
    return new Promise(function (resolve) {
      var settled = false;
      function done(v) { if (!settled) { settled = true; resolve(v); } }

      var selectId = nextId('psm-select-input');
      var wrap = el('div');
      if (opts.message) { wrap.appendChild(el('p', { class: 'psm-help', text: opts.message })); }
      var field = el('div', { class: 'psm-field' });
      if (opts.label !== null) { field.appendChild(el('label', { class: 'psm-label', for: selectId, text: opts.label || opts.title || 'Select Option' })); }
      var selectEl = el('select', {
        class: 'psm-select form-input',
        id: selectId,
        'data-autofocus': '',
        style: 'width: 100%; padding: 0.6rem 0.75rem; border-radius: var(--psm-r-md, 0.5rem); border: 1px solid var(--psm-border-strong); background: var(--psm-surface); color: var(--psm-text); font-size: 0.95rem;'
      });
      var options = opts.options || [];
      options.forEach(function (opt) {
        var val = typeof opt === 'object' ? opt.value : opt;
        var lab = typeof opt === 'object' ? opt.label : opt;
        var optEl = el('option', { value: val, text: lab });
        if (String(val) === String(opts.value)) { optEl.selected = true; }
        selectEl.appendChild(optEl);
      });
      field.appendChild(selectEl);
      if (opts.help) { field.appendChild(el('p', { class: 'psm-help', text: opts.help })); }
      wrap.appendChild(field);

      var d = dialog({
        title: opts.title || 'Select an option',
        tone: opts.tone || 'primary',
        icon: opts.icon === undefined ? null : opts.icon,
        body: wrap,
        initialFocus: '#' + selectId,
        buttons: [
          { label: opts.cancelText || 'Cancel', variant: 'ghost', value: null, onClick: function () { done(null); } },
          { label: opts.confirmText || 'Save', variant: 'primary', value: undefined, onClick: function () { done(selectEl.value); } }
        ],
        onClose: function () { done(null); }
      });
      selectEl.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); var v = selectEl.value; d.close(v); done(v); }
      });
    });
  }

  /**
   * Synchronous inline-handler adapter for the attribute forms
   *   onclick="return confirm('…')"   /  onsubmit="return confirm('…')"
   * Usage: return PSM.ask(event, { message:'…', href:this.href })
   *        return PSM.ask(event, { message:'…', submit:this })
   * Cancels the native action immediately, then performs it only if confirmed.
   * Always returns false so the browser never performs the default action twice.
   */
  function ask(event, opts) {
    if (event && event.preventDefault) {
      event.preventDefault();
      if (event.stopPropagation) { event.stopPropagation(); }
    }
    if (typeof opts === 'string') { opts = { message: opts }; }
    opts = opts || {};
    confirm(opts).then(function (ok) {
      if (!ok) { return; }
      if (typeof opts.onConfirm === 'function') { opts.onConfirm(); return; }
      if (opts.href) { window.location.href = opts.href; return; }
      if (opts.submit) {
        var form = typeof opts.submit === 'string' ? document.getElementById(opts.submit) : opts.submit;
        if (form && form.tagName === 'FORM') {
          /* Plain submit() so our own onsubmit handler is not re-entered. */
          window.HTMLFormElement.prototype.submit.call(form);
        }
      }
    });
    return false;
  }

  /**
   * Live-filter tbody rows of `table` by free text in `input`.
   * opts.columns      — array of cell indexes or row-scoped CSS selectors to search
   * opts.hideTable    — hide the <table> itself when nothing matches (legacy idiom)
   * opts.emptySelector— element to toggle `.hidden` on when nothing matches
   * opts.onFilter     — callback(shownCount)
   */
  function filterTable(input, table, opts) {
    if (!input || !table) { return function () {}; }
    opts = opts || {};
    var tbody = table.tBodies[0];
    if (!tbody) { return function () {}; }

    function apply() {
      // Re-read the rows on every pass: several pages rebuild their tbody on a poll.
      var rows = Array.prototype.slice.call(tbody.rows);
      var q = (input.value || '').trim().toLowerCase();
      var shown = 0;
      rows.forEach(function (row) {
        var hay = (opts.columns
          ? opts.columns.map(function (c) {
              // A column may be a cell index or a CSS selector scoped to the row.
              var cell = typeof c === 'string' ? row.querySelector(c) : row.cells[c];
              return cell ? cell.textContent : '';
            }).join(' ')
          : row.textContent
        ).toLowerCase();
        var match = !q || hay.indexOf(q) !== -1;
        row.style.display = match ? '' : 'none';
        if (match) { shown += 1; }
      });
      if (opts.hideTable) { table.style.display = shown ? '' : 'none'; }
      if (opts.emptySelector) {
        var emptyEl = document.querySelector(opts.emptySelector);
        if (emptyEl) {
          emptyEl.classList.toggle('hidden', shown !== 0);
          emptyEl.style.display = (shown !== 0) ? 'none' : 'flex';
        }
      }
      if (typeof opts.onFilter === 'function') { opts.onFilter(shown); }
      return shown;
    }

    input.addEventListener('input', apply);
    input.addEventListener('search', apply);
    apply();
    return apply;
  }

  /** Click-to-sort a table by column index; numeric detection per column. */
  function sortTable(table, opts) {
    if (!table) { return; }
    opts = opts || {};
    var tbody = table.tBodies[0];
    var headers = table.tHead ? Array.prototype.slice.call(table.tHead.rows[0].cells) : [];
    var state = { index: -1, dir: 1 };

    headers.forEach(function (th, i) {
      if (opts.skip && opts.skip.indexOf(i) !== -1) { return; }
      th.style.cursor = 'pointer';
      th.setAttribute('role', 'button');
      th.setAttribute('tabindex', '0');
      th.setAttribute('aria-sort', 'none');
      function toggle() { order(i); }
      th.addEventListener('click', toggle);
      th.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });
    });

    function order(i) {
      state.dir = (state.index === i) ? -state.dir : 1;
      state.index = i;
      var rows = Array.prototype.slice.call(tbody.rows);
      var numeric = rows.every(function (r) {
        var t = r.cells[i] ? r.cells[i].textContent.replace(/[,%\s]/g, '') : '';
        return t === '' || !isNaN(Number(t));
      });
      rows.sort(function (a, b) {
        var av = a.cells[i] ? a.cells[i].textContent.trim() : '';
        var bv = b.cells[i] ? b.cells[i].textContent.trim() : '';
        var cmp = numeric
          ? (Number(av.replace(/[,%\s]/g, '')) || 0) - (Number(bv.replace(/[,%\s]/g, '')) || 0)
          : av.localeCompare(bv, undefined, { numeric: true, sensitivity: 'base' });
        return cmp * state.dir;
      });
      rows.forEach(function (r) { tbody.appendChild(r); });
      headers.forEach(function (h, j) { h.setAttribute('aria-sort', j === i ? (state.dir === 1 ? 'ascending' : 'descending') : 'none'); });
    }
    return order;
  }

  /* ---------------------------------------------------------------------
     Tabs — progressive enhancement over existing .tab / .tab-content markup
     --------------------------------------------------------------------- */
  function tabs(root) {
    if (!root) { return; }
    var strip = root.querySelector('[role="tablist"], .psm-tabs');
    if (!strip) { return; }
    var buttons = Array.prototype.slice.call(strip.querySelectorAll('button, .psm-tab'));
    buttons.forEach(function (btn, i) {
      btn.setAttribute('role', 'tab');
      var panelId = btn.getAttribute('data-target') || btn.getAttribute('aria-controls');
      if (panelId) {
        btn.setAttribute('aria-controls', panelId);
        var panel = document.getElementById(panelId);
        if (panel) { panel.setAttribute('role', 'tabpanel'); panel.setAttribute('aria-labelledby', btn.id || (btn.id = nextId('psm-tab'))); }
      }
      btn.addEventListener('click', function () { select(i); });
      btn.addEventListener('keydown', function (e) {
        var d = e.key === 'ArrowRight' ? 1 : (e.key === 'ArrowLeft' ? -1 : 0);
        if (!d) { return; }
        e.preventDefault();
        var next = (i + d + buttons.length) % buttons.length;
        buttons[next].focus();
        select(next);
      });
    });
    function select(active) {
      buttons.forEach(function (b, i) {
        b.setAttribute('aria-selected', i === active ? 'true' : 'false');
        b.classList.toggle('is-active', i === active);
        var id = b.getAttribute('aria-controls') || b.getAttribute('data-target');
        var panel = id ? document.getElementById(id) : null;
        if (panel) { panel.hidden = i !== active; }
      });
    }
    select(Math.max(0, buttons.findIndex(function (b) { return b.classList.contains('active') || b.getAttribute('aria-selected') === 'true'; })));
  }

  /* ---------------------------------------------------------------------
     Number formatting helpers used by dashboards
     --------------------------------------------------------------------- */
  function formatNumber(n, decimals) {
    var v = Number(n);
    if (!isFinite(v)) { return String(n == null ? '' : n); }
    return v.toLocaleString(undefined, { minimumFractionDigits: decimals || 0, maximumFractionDigits: decimals || 0 });
  }
  function formatPercent(part, total, decimals) {
    var t = Number(total);
    if (!t) { return '0%'; }
    return formatNumber((Number(part) / t) * 100, decimals === undefined ? 0 : decimals) + '%';
  }

  window.PSM = {
    escapeHtml: escapeHtml,
    el: el,
    onReady: onReady,
    toast: toast,
    dialog: dialog,
    confirm: confirm,
    alert: alert,
    prompt: prompt,
    select: select,
    ask: ask,
    filterTable: filterTable,
    sortTable: sortTable,
    tabs: tabs,
    formatNumber: formatNumber,
    formatPercent: formatPercent
  };
})();
