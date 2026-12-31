// Tiny fetch wrapper for the admin JSON API (/api/admin/*).
// Keeps the mount path (e.g. /pc_app) and the session CSRF token in sync.

const state = { base: '', csrf: '' };

export function initBoot(boot) {
  if (boot && typeof boot.base === 'string') state.base = boot.base;
  if (boot && typeof boot.csrf === 'string') state.csrf = boot.csrf;
}

export function getBase() {
  return state.base;
}

export function getCsrf() {
  return state.csrf;
}

/** /assets/... URL that works at the web root and in a sub folder. */
export function asset(path) {
  return state.base + '/assets/' + path;
}

/** App URL (e.g. appUrl('/files/3')). */
export function appUrl(path) {
  return state.base + path;
}

export class ApiError extends Error {
  constructor(message, status, data) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.data = data || {};
  }
}

export async function api(path, { method = 'GET', body, form, signal } = {}) {
  const opts = { method, credentials: 'same-origin', headers: { Accept: 'application/json' }, signal };
  if (method !== 'GET') opts.headers['X-CSRF-Token'] = state.csrf;
  if (form) {
    opts.body = form;
  } else if (body !== undefined) {
    opts.headers['Content-Type'] = 'application/json';
    opts.body = JSON.stringify(body);
  }

  let res;
  try {
    res = await fetch(state.base + '/api/admin/' + path, opts);
  } catch (err) {
    if (err && err.name === 'AbortError') throw err;
    throw new ApiError('Could not reach the server. Check your connection and try again.', 0);
  }

  let data = null;
  try {
    data = await res.json();
  } catch (err) {
    data = null;
  }
  if (data && typeof data.csrf === 'string') state.csrf = data.csrf;
  if (data && data.session && typeof data.session.csrf === 'string') state.csrf = data.session.csrf;
  if (data && data.session && typeof data.session.base === 'string') state.base = data.session.base;

  if (!res.ok || !data || data.ok === false) {
    throw new ApiError((data && data.error) || 'Request failed (HTTP ' + res.status + ').', res.status, data || {});
  }
  return data;
}
