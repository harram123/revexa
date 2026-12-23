/* CareVMA-style pagination progress for the existing compiled Team CRM UI.
 * UI-only: never intercept fetch, mutate React state, or issue API requests.
 * Selectors and exact read endpoints follow the current Team CRM components.
 */
(() => {
  'use strict';
  if (document.getElementById('crm-pagination-progress')) return;
  const bar = document.createElement('div');
  bar.id = 'crm-pagination-progress';
  bar.hidden = true;
  bar.setAttribute('aria-hidden', 'true');
  const wave = document.createElement('span');
  wave.className = 'crm-pagination-wave';
  bar.append(wave);
  const announcement = document.createElement('span');
  announcement.id = 'crm-pagination-announcement';
  announcement.setAttribute('role', 'status');
  announcement.setAttribute('aria-live', 'polite');
  document.body.append(bar, announcement);

  const MAX_MS = 22000; // Bounded independently of the existing API timeout.
  const MIN_MS = 180;
  const CHECK_MS = 90;
  const CLICK_GRACE_MS = 1250; // Covers the existing 250ms debounced page reads.
  const labelOf = button => (button.getAttribute('aria-label') || button.textContent || '').trim().replace(/\s+/g, ' ');
  const pagerButtons = '.pager button, .cvchat-contactpager button, button.cvchat-pagebutton';
  let active = null;

  function targetFor(button) {
    if (!button || button.matches(':disabled,[aria-disabled="true"]')) return null;
    const label = labelOf(button);
    const pager = button.closest('.pager, .cvchat-contactpager');
    const main = button.closest('.enterprise-main');
    if (!main) return null;
    if (button.classList.contains('cvchat-pagebutton')) {
      const scope = button.closest('.cvchat-thread');
      if (!scope) return null;
      const type = /^(Older messages|Newer messages)$/i.test(label) ? 'history' :
        /^Browse older files$/i.test(label) ? 'media' : /^Search older messages$/i.test(label) ? 'search' : '';
      if (!type) return null;
      return {scope, pager: button, matches: p => new RegExp('^/api/chat/\\d+/' + type + '$').test(p)};
    }
    // Only page controls: not search, refresh, filters, Select page, or navigation.
    if (!pager || !/^(Previous|Next)(?: contacts| calls)?$|^(First|Last)(?: page)?$|^\d+$/i.test(label) ||
        button.getAttribute('aria-current') === 'page') return null;
    let path, scope;
    if (pager.classList.contains('cvchat-contactpager')) {
      path = / calls$/i.test(label) ? '/api/calls/history' : '/api/contacts';
      scope = pager.closest('.cvchat-contacts');
    } else if (pager.classList.contains('dca-pager')) {
      scope = pager.closest('.dca-section');
      path = scope?.querySelector('.dca-filters') ? '/api/dashboard/chat-users' : '/api/dashboard/chat-conversations';
    } else {
      const definitions = {
        people: ['/api/people', '.people-panel'],
        attendance: ['/api/workforce/attendance', '.wf-list'],
        leave: ['/api/workforce/leave', '.wf-list'],
        overtime: ['/api/workforce/attendance', '.wf-list'],
        'live-workforce': ['/api/workforce/live', '.live-command'],
        permissions: ['/api/permissions/people', '.perm-people'],
        'activity-logs': ['/api/logs', '.enterprise-logs']
      };
      const definition = definitions[main.dataset.page];
      if (!definition) return null;
      path = definition[0];
      scope = pager.closest(definition[1]);
    }
    return scope ? {scope, pager, matches: p => p === path} : null;
  }

  function stop(state = active) {
    if (!state || active !== state) return;
    active = null;
    clearTimeout(state.timer);
    state.observer?.disconnect();
    bar.hidden = true;
    announcement.textContent = '';
  }

  function explicitlyLoading(state) {
    // Keep the inspection scoped to the affected list, not the live timer cards.
    if (state.scope.querySelector('[aria-busy="true"]')) return true;
    const hints = state.scope.querySelectorAll('.pager > span,.cvchat-listnotice,.cvchat-historyinfo,.live-empty > strong,.perm-person-list > p,.dca-table td[colspan]');
    for (const node of hints) if (/^(Loading(?:\s|\u2026|\.)|Searching(?:\s|\u2026|\.))/i.test(node.textContent.trim())) return true;
    return false;
  }

  function controlsBusy(state) {
    if (state.pager.tagName === 'BUTTON') return state.pager.isConnected && state.pager.disabled;
    const controls = [...state.pager.querySelectorAll('button')];
    return controls.length > 0 && controls.every(b => b.disabled || b.getAttribute('aria-disabled') === 'true');
  }

  function recordEntries(state, entries) {
    if (active !== state) return;
    for (const entry of entries) {
      if (entry.startTime < state.started || !['fetch', 'xmlhttprequest'].includes(entry.initiatorType)) continue;
      let url;
      try { url = new URL(entry.name, location.href); } catch { continue; }
      if (url.origin !== location.origin || !state.matches(url.pathname)) continue;
      // A CSRF rejection is not the final read: the existing API may recover and retry.
      if (entry.responseStatus === 419) continue;
      state.completed = Math.max(state.completed, entry.responseEnd || performance.now());
    }
  }

  function check(state) {
    if (active !== state) return;
    const now = performance.now(), age = now - state.started;
    if (!state.scope.isConnected || !state.pager.isConnected || age >= MAX_MS || !navigator.onLine) { stop(state); return; }
    if (!state.observer) recordEntries(state, performance.getEntriesByType?.('resource') || []);
    const loading = explicitlyLoading(state), disabled = controlsBusy(state);
    if (loading || disabled) state.sawBusy = true;
    // On a normal response, give React a paint window before hiding. A final
    // empty or rejected result may legitimately leave both controls disabled.
    if (age >= MIN_MS && state.completed && now - state.completed >= MIN_MS && !loading) { stop(state); return; }
    // DOM-only fallback for browsers without ResourceTiming or failed/aborted reads.
    if (age >= MIN_MS && state.sawBusy && !loading && !disabled) { stop(state); return; }
    // A cached/local page can be ready immediately; its silent revalidation
    // must not keep the progress bar alive or make navigation feel slower.
    if (age >= CLICK_GRACE_MS && !loading && !disabled && !state.sawBusy) { stop(state); return; }
    state.timer = setTimeout(() => check(state), CHECK_MS);
  }

  function start(target) {
    stop();
    const state = {...target, started: performance.now(), completed: 0, sawBusy: false, observer: null, timer: null};
    active = state;
    // Observe resource completion without wrapping the application's fetch or API.
    if ('PerformanceObserver' in window) {
      try {
        state.observer = new PerformanceObserver(list => recordEntries(state, list.getEntries()));
        state.observer.observe({type: 'resource', buffered: true});
      } catch { state.observer?.disconnect(); state.observer = null; }
    }
    bar.hidden = false;
    announcement.textContent = 'Loading page';
    state.timer = setTimeout(() => check(state), CHECK_MS);
  }

  document.addEventListener('click', event => {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;
    const button = event.target?.closest?.(pagerButtons);
    // Clicking a disabled boundary must not cancel an in-flight page.
    if (button?.matches(':disabled,[aria-disabled="true"]')) return;
    const target = targetFor(button);
    if (target && navigator.onLine) start(target);
    // Unrelated intentional interaction cancels any stale progress display.
    else if (active && event.target?.closest?.('a,button,select,input,textarea')) stop();
  }, {capture: true, passive: true});
  for (const type of ['input', 'change']) document.addEventListener(type, event => {
    if (active && event.target?.matches?.('input,select,textarea')) stop();
  }, {capture: true, passive: true});
  for (const type of ['crm:navigation', 'crm:logout', 'popstate', 'pagehide', 'offline']) window.addEventListener(type, () => stop());
  document.addEventListener('visibilitychange', () => { if (document.hidden) stop(); });
})();
