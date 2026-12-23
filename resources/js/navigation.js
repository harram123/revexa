// Workspace URLs are intentionally explicit. The Laravel web routes serve the same
// shell; existing authenticated API endpoints still enforce all data permissions.
import {allowed} from './workspacePermissions.js';
const pages = Object.freeze([
  { page: 'Dashboard', path: '/dashboard', roles: ['admin', 'hr', 'employee'] },
  { page: 'People', path: '/people', roles: ['admin', 'hr'], permission: 'people.view' },
  { page: 'Live workforce', path: '/live-workforce', roles: ['admin', 'hr'], permission: 'attendance.view' },
  { page: 'Attendance', path: '/attendance', roles: ['admin', 'hr', 'employee'], staffPermission: 'attendance.view' },
  { page: 'Leave', path: '/leave', roles: ['admin', 'hr', 'employee'], staffPermission: 'leave.view' },
  { page: 'Overtime', path: '/overtime', roles: ['admin', 'hr', 'employee'], staffPermission: 'overtime.view' },
  { page: 'Messenger', path: '/messenger', roles: ['admin', 'hr', 'employee'], permission: 'messenger.access' },
  { page: 'Permissions', path: '/permissions', roles: ['admin'] },
  { page: 'My profile', path: '/profile', roles: ['admin', 'hr', 'employee'] },
  { page: 'Security', path: '/security', roles: ['admin', 'hr', 'employee'], hidden: true, directOnly: true },
  { page: 'Activity logs', path: '/activity-logs', roles: ['admin'] },
  { page: 'System health', path: '/system-health', roles: ['admin'], hidden: true, directOnly: true },
]);

export function pathnameOf(location) {
  return location.split('?')[0].replace(/\/+$/, '') || '/';
}

export function availablePages(role,permissions) {
  return pages.filter(entry => !entry.hidden && entry.roles.includes(role) && (!entry.permission||allowed({role,permissions},entry.permission)) && (!entry.staffPermission||role==='employee'||allowed({role,permissions},entry.staffPermission))).map(entry => entry.page);
}

export function pathForPage(page) {
  if (page === 'Call history') return pathForMessengerTab('calls');
  return pages.find(entry => entry.page === page)?.path || '/dashboard';
}

export function resolveWorkspacePage(location, role, permissions) {
  const path = pathnameOf(location) === '/call-history' ? '/messenger' : pathnameOf(location);
  return pages.find(entry => (!entry.hidden || entry.directOnly) && entry.path === path && entry.roles.includes(role) && (!entry.permission||allowed({role,permissions},entry.permission)) && (!entry.staffPermission||role==='employee'||allowed({role,permissions},entry.staffPermission)))?.page || 'Dashboard';
}

export function isWorkspacePath(location) {
  return pathnameOf(location) === '/call-history' || pages.some(entry => entry.path === pathnameOf(location));
}

// Keep the existing server-side /call-history route as a legacy deep link.
export function messengerTab(location) {
  if (pathnameOf(location) === '/call-history') return 'calls';
  const query = new URLSearchParams(location.includes('?') ? location.slice(location.indexOf('?') + 1) : '');
  return pathnameOf(location) === '/messenger' && query.get('tab') === 'calls' ? 'calls' : 'chats';
}

export function pathForMessengerTab(tab) {
  return tab === 'calls' ? '/messenger?tab=calls' : '/messenger';
}

export function isActivationPath(location) {
  return /^\/activate\/[^/]+$/.test(pathnameOf(location));
}

export function canonicalWorkspaceLocation(location, role, permissions) {
  // A manual invite can be opened in a new tab while an administrator is signed in.
  if (isActivationPath(location)) return location;
  const page = resolveWorkspacePage(location, role, permissions);
  if(page==='Messenger'&&messengerTab(location)==='calls'&&!allowed({role,permissions},'calls.history'))return pathForMessengerTab('chats');
  if (page === 'Messenger' && pathnameOf(location) === '/call-history') return pathForMessengerTab('calls');
  if (pathnameOf(location) !== pathForPage(page)) return page === 'Messenger' ? pathForMessengerTab(messengerTab(location)) : pathForPage(page);
  return location;
}

export const currentLocation = () => window.location.pathname + window.location.search;
export function subscribeLocation(notify) {
  window.addEventListener('popstate', notify);
  window.addEventListener('crm:navigation', notify);
  return () => {
    window.removeEventListener('popstate', notify);
    window.removeEventListener('crm:navigation', notify);
  };
}

export function navigate(path, { replace = false } = {}) {
  // This function accepts only internal page paths, not arbitrary redirect URLs.
  if (!path.startsWith('/') || path.startsWith('//') || path.includes('\\')) return;
  const next = new URL(path, window.location.origin);
  if (next.origin !== window.location.origin) return;
  if (currentLocation() === next.pathname + next.search && !window.location.hash) return;
  window.history[replace ? 'replaceState' : 'pushState'](null, '', next.pathname + next.search);
  window.dispatchEvent(new Event('crm:navigation'));
}

export function followPage(event, go, page) {
  // Keep native open-in-new-tab, copy-link and modified-click behaviour.
  if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
  event.preventDefault();
  go(page);
}
