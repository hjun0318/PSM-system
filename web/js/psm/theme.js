/* ==========================================================================
   PSM Design System — theme.js
   --------------------------------------------------------------------------
   Must be the FIRST script loaded (placed in <head>, before the body paints)
   so the resolved theme is on <html> before first paint — no flash.

   Behaviour (as agreed): follows the operating-system preference by default,
   and lets the user override to Light or Dark. The choice persists in
   localStorage under the key "psm-theme".

   The toggle button is INJECTED into .topbar-right when that element exists
   and no toggle is already present, so all ~40 pages get it without a markup
   edit. If the topbar is absent the script still themes the page.

   Public API:
     PSMTheme.pref()          -> 'auto' | 'light' | 'dark'
     PSMTheme.resolved()      -> 'light' | 'dark'
     PSMTheme.set('dark')     -> persist + apply
     PSMTheme.cycle()         -> auto → light → dark → auto
   ========================================================================== */
(function () {
  'use strict';

  var KEY = 'psm-theme';
  var root = document.documentElement;
  try {
    if (localStorage.getItem('psm-sidebar-collapsed') === 'true' && window.innerWidth >= 1024) {
      root.classList.add('psm-sidebar-collapsed');
    }
  } catch (e) {}
  var mql = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  var pref = 'auto';

  function readPref() {
    try {
      var v = localStorage.getItem(KEY);
      if (v === 'light' || v === 'dark' || v === 'auto') { return v; }
    } catch (e) { /* private mode / storage disabled — fall through */ }
    return 'auto';
  }

  function resolve(p) {
    if (p === 'light' || p === 'dark') { return p; }
    return (mql && mql.matches) ? 'dark' : 'light';
  }

  function apply(p) {
    var themed = resolve(p);
    root.setAttribute('data-theme', themed);
    root.setAttribute('data-theme-pref', p);
    var meta = document.querySelector('meta[name="theme-color"]');
    if (!meta) {
      meta = document.createElement('meta');
      meta.setAttribute('name', 'theme-color');
      document.head.appendChild(meta);
    }
    meta.setAttribute('content', themed === 'dark' ? '#0b1220' : '#f5f7fb');
  }

  /* ---- run immediately, before first paint ------------------------------ */
  pref = readPref();
  apply(pref);

  var LABEL = {
    auto:  'Theme: follow system',
    light: 'Theme: light',
    dark:  'Theme: dark'
  };
  var ICONS = {
    auto: '<svg class="psm-icon-auto" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 3v18"/><path d="M12 3a9 9 0 0 1 0 18" fill="currentColor" stroke="none"/></svg>',
    light: '<svg class="psm-icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4.2"/><path d="M12 2.5v2.2M12 19.3v2.2M2.5 12h2.2M19.3 12h2.2M5 5l1.6 1.6M17.4 17.4 19 19M19 5l-1.6 1.6M6.6 17.4 5 19"/></svg>',
    dark:  '<svg class="psm-icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a7 7 0 1 0 10.5 10.5Z"/></svg>'
  };

  function sync() {
    var btns = document.querySelectorAll('.psm-theme-toggle__btn');
    for (var i = 0; i < btns.length; i++) {
      btns[i].setAttribute('title', LABEL[pref] + ' (click to change)');
      btns[i].setAttribute('aria-label', LABEL[pref] + ' — click to change');
      btns[i].setAttribute('data-pref', pref);
    }
  }

  function render(btn) {
    /* Show all three icons; CSS reveals the one matching data-theme-pref. */
    btn.innerHTML = ICONS.auto + ICONS.light + ICONS.dark;
  }

  function mount(container) {
    if (!container || container.querySelector('.psm-theme-toggle__btn')) { return null; }
    var wrap = document.createElement('span');
    wrap.className = 'psm-theme-toggle';
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'psm-theme-toggle__btn';
    render(btn);
    btn.addEventListener('click', function () { PSMTheme.cycle(); });
    wrap.appendChild(btn);
    container.insertBefore(wrap, container.firstChild);
    return btn;
  }

  var PSMTheme = {
    pref: function () { return pref; },
    resolved: function () { return resolve(pref); },
    set: function (p) {
      pref = (p === 'light' || p === 'dark') ? p : 'auto';
      try { localStorage.setItem(KEY, pref); } catch (e) {}
      apply(pref);
      sync();
      return pref;
    },
    cycle: function () {
      return PSMTheme.set(pref === 'auto' ? 'light' : (pref === 'light' ? 'dark' : 'auto'));
    },
    mount: mount
  };
  window.PSMTheme = PSMTheme;

  /* ---- follow the OS live while the preference is "auto" ---------------- */
  if (mql) {
    var onSystemChange = function () { if (pref === 'auto') { apply(pref); sync(); } };
    if (mql.addEventListener) { mql.addEventListener('change', onSystemChange); }
    else if (mql.addListener) { mql.addListener(onSystemChange); }
  }

  /* ---- inject the toggle once the topbar exists ------------------------- */
  function boot() {
    var right = document.querySelector('.topbar-right');
    if (right) { mount(right); }
    sync();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
