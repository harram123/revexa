/* Team CRM: foreground navigation and pagination only. No new network requests. */
(() => {
  'use strict';
  const root = document.getElementById('root');
  const loader = document.getElementById('crm-workspace-loader-v3');
  if (!root || !loader || document.documentElement.dataset.crmWorkspaceLoader === '3') return;
  document.documentElement.dataset.crmWorkspaceLoader = '3';
  const label = loader.querySelector('[data-crm-loader-label]');
  const PAGE = {
    '/dashboard':'dashboard', '/people':'people', '/live-workforce':'live-workforce',
    '/attendance':'attendance', '/leave':'leave', '/overtime':'overtime',
    '/messenger':'messenger', '/call-history':'messenger', '/permissions':'permissions',
    '/profile':'my-profile', '/security':'security', '/activity-logs':'activity-logs',
    '/system-health':'system-health'
  };
  // Only reads used by the current visible page. Presence, unread counts, sync,
  // typing, timers, broadcasts, writes and uploads are intentionally excluded.
  const READS = {
    dashboard:/^\/api\/(dashboard\/(analytics|chat-users|chat-conversations)|workforce\/(state|attendance|leave))$/,
    people:/^\/api\/people$/,
    'live-workforce':/^\/api\/workforce\/live$/,
    attendance:/^\/api\/workforce\/(state|attendance)$/,
    overtime:/^\/api\/workforce\/(state|attendance)$/,
    leave:/^\/api\/workforce\/(state|leave)$/,
    messenger:/^\/api\/(contacts|calls\/history|chat\/\d+\/(history|search|media))$/,
    permissions:/^\/api\/permissions(?:\/people|\/users\/\d+)?$/,
    security:/^\/api\/security\/sessions$/,
    'activity-logs':/^\/api\/logs$/,
    'system-health':/^\/api\/system\/health$/
  };
  const PAGERS = '.pager button,.cvchat-contactpager button,button.cvchat-pagebutton';
  const BUSY = '[aria-busy="true"], [role="status"], .pager > span, .cvchat-listnotice, .cvchat-historyinfo, .live-empty > strong, .perm-person-list > p, .perm-editor > p, .dash-toolbar small, .people-empty, .wf-empty, .dca-table td[colspan], .wf-clock-top h2';
  const MIN_MS = 420, QUIET_MS = 200, TICK_MS = 70, MAX_MS = 24000;
  let active = null, timer = null, lastRoute = route();
  function route() { return location.pathname.replace(/\/+$/, '') + location.search || '/'; }
  function expectedPage() { return PAGE[location.pathname.replace(/\/+$/, '') || '/'] || null; }
  function main() { return root.querySelector('.enterprise-main[data-page]'); }
  function visible(el) { return !!el && el.isConnected && el.getClientRects().length > 0; }
  function stop() {
    if (timer !== null) clearTimeout(timer);
    timer = null; active = null; loader.hidden = true;
  }
  function begin(kind, options = {}) {
    stop();
    if (document.hidden || navigator.onLine === false) return;
    const t = performance.now();
    active = {kind, page:expectedPage(), started:t, quiet:t, pending:0, ...options};
    label.textContent = kind === 'boot' ? 'Loading workspace…' : 'Loading page…';
    loader.dataset.mode = kind;
    loader.hidden = false;
    timer = setTimeout(check, TICK_MS);
  }
  function busy(scope) {
    if (!scope) return false;
    for (const el of scope.querySelectorAll(BUSY)) {
      if (!visible(el)) continue;
      if (el.getAttribute('aria-busy') === 'true' || /^(?:Loading|Searching)(?:\s|…|\.|$)/i.test(el.textContent.trim())) return true;
    }
    return false;
  }
  function ready(s) {
    if (s.kind === 'pagination') {
      if (!s.scope.isConnected) return true;
      return !busy(s.scope);
    }
    const page = main();
    // The shell exists before its lazy React page and its first data are ready.
    if (visible(page)) {
      if (s.page && page.dataset.page !== s.page) return false;
      if (!page.children.length) return false;
      return !busy(page);
    }
    // The auth/activation screen is a successful render too. Never block login.
    return visible(root.querySelector('.auth'));
  }
  function check() {
    const s = active;
    if (!s) return;
    const t = performance.now();
    if (document.hidden || navigator.onLine === false || t - s.started >= MAX_MS) { stop(); return; }
    if (!ready(s) || s.pending > 0) s.quiet = t;
    else if (t - s.started >= MIN_MS && t - s.quiet >= QUIET_MS) { stop(); return; }
    timer = setTimeout(check, TICK_MS);
  }
  function pathForPagination(button, pager, page) {
    if (button.classList.contains('cvchat-pagebutton')) {
      const text = button.textContent.trim();
      return new RegExp('^/api/chat/\\d+/' + (/files/i.test(text) ? 'media' : /search/i.test(text) ? 'search' : 'history') + '$');
    }
    if (pager.classList.contains('cvchat-contactpager')) {
      return /calls/i.test(button.getAttribute('aria-label') || button.title || '') ? /^\/api\/calls\/history$/ : /^\/api\/contacts$/;
    }
    if (pager.classList.contains('dca-pager')) {
      return pager.closest('.dca-section')?.querySelector('.dca-filters') ? /^\/api\/dashboard\/chat-users$/ : /^\/api\/dashboard\/chat-conversations$/;
    }
    return READS[page];
  }
  // Observe matching foreground fetches without altering requests, responses,
  // abort signals, return promises, retries, or response-body consumption.
  // DOM busy indicators and a hard timeout remain usable without fetch support.
  const nativeFetch = window.fetch;
  if (typeof nativeFetch === 'function') {
    try {
      window.fetch = function (...args) {
        const result = Reflect.apply(nativeFetch, this, args);
        const s = active;
        if (!s) return result;
        try {
          const request = args[0];
          const method = String(args[1]?.method ?? request?.method ?? 'GET').toUpperCase();
          const url = new URL(typeof request === 'string' || request instanceof URL ? request : request?.url, location.href);
          const pattern = s.kind === 'pagination' ? s.pattern : READS[s.page];
          const bootstrap = s.kind === 'boot' && /^\/api\/(me|invite\/[^/]+)$/.test(url.pathname);
          if (method === 'GET' && url.origin === location.origin && (bootstrap || pattern?.test(url.pathname))) {
            s.pending++; s.quiet = performance.now();
            const finished = () => { s.pending--; if (active === s) s.quiet = performance.now(); };
            // Both handlers settle; the original promise is returned untouched.
            result.then(finished, finished);
          }
        } catch (_) { /* cosmetic progress must never break the application */ }
        return result;
      };
    } catch (_) { /* read-only fetch: use the rendered loading state instead */ }
  }
  function navigation() {
    const next = route();
    if (next === lastRoute) return;
    lastRoute = next;
    begin('navigation');
  }
  window.addEventListener('crm:navigation', navigation);
  window.addEventListener('popstate', navigation);
  for (const event of ['crm:logout','pagehide','offline']) window.addEventListener(event, stop);
  document.addEventListener('visibilitychange', () => { if (document.hidden) stop(); });
  document.addEventListener('click', event => {
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const button = event.target instanceof Element ? event.target.closest(PAGERS) : event.target?.parentElement?.closest(PAGERS);
    if (!button || button.matches(':disabled,[aria-disabled="true"],[aria-current="page"]')) return;
    const text = (button.getAttribute('aria-label') || button.textContent || button.title || '').trim();
    if (!/^(?:(?:Previous|Next|First|Last)(?:\s+(?:page|contacts|calls))?|\d+|Older messages|Newer messages|Browse older files|Search older messages)$/i.test(text)) return;
    const pager = button.closest('.pager,.cvchat-contactpager') || button;
    const scope = button.closest('.dca-section,.people-panel,.wf-list,.live-command,.perm-people,.enterprise-logs,.cvchat-contacts,.cvchat-thread,.panel') || main() || root;
    begin('pagination', {scope, pattern:pathForPagination(button, pager, main()?.dataset.page)});
  }, true);
  // Search/filter interactions cancel pagination only, not a genuine route load.
  for (const event of ['input','change']) document.addEventListener(event, e => {
    if (active?.kind === 'pagination' && e.target instanceof Element && e.target.matches('input,select,textarea')) stop();
  }, true);
  // On hard reload or a direct URL, show the same loader while React starts.
  if (!ready({kind:'boot', page:expectedPage()})) begin('boot');
})();
