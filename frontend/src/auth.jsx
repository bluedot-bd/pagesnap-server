import React, { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { Link, useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { api, getBase, initBoot } from './api';
import { BrandMark, Credit, Icon, SubmitButton, ThemeSwitch, useTheme, useToast } from './ui';

// ---------------------------------------------------------------------------
// Session context
// ---------------------------------------------------------------------------

const AuthCtx = createContext(null);

export function useAuth() {
  return useContext(AuthCtx);
}

export function AuthProvider({ children }) {
  const [session, setSession] = useState(null);

  const refresh = useCallback(async () => {
    try {
      const payload = await api('session');
      initBoot({ base: payload.base, csrf: payload.csrf });
      setSession(payload);
      return payload;
    } catch (err) {
      setSession({ adminExists: true, authenticated: false, emailRequired: true, csrf: '', base: getBase(), offline: err.message });
      return null;
    }
  }, []);

  useEffect(() => {
    refresh();
  }, [refresh]);

  const value = useMemo(() => ({ session, setSession, refresh }), [session, refresh]);
  return <AuthCtx.Provider value={value}>{children}</AuthCtx.Provider>;
}

/** Store a session payload returned by login/setup and keep the API boot state in sync. */
export function applySession(setSession, payload) {
  if (!payload) return;
  initBoot({ base: payload.base, csrf: payload.csrf });
  setSession(payload);
}

export function useTitle(title) {
  useEffect(() => {
    document.title = title ? title + ' · Page Snap Server' : 'Page Snap Server';
  }, [title]);
}

export function safeNext(value) {
  if (typeof value !== 'string') return '/files';
  const v = value.trim();
  if (v === '' || v[0] !== '/' || v.startsWith('//') || v.includes('\\')) return '/files';
  if (/[\x00-\x1F\x7F]/.test(v)) return '/files';
  return v;
}

export function retryMessage(seconds) {
  return 'Too many sign-in attempts. Try again in ' + (seconds >= 120 ? Math.ceil(seconds / 60) + ' minutes' : Math.max(1, seconds) + ' seconds') + '.';
}

/**
 * Run an async action from an admin page: a 401 sends the browser to the
 * login screen, any other failure becomes an error toast. Returns the result
 * or null when it failed.
 */
export function useRun() {
  const { refresh } = useAuth();
  const navigate = useNavigate();
  const toast = useToast();
  return useCallback(
    async (fn) => {
      try {
        return await fn();
      } catch (err) {
        if (err && err.status === 401) {
          await refresh();
          navigate('/login', { replace: true });
          return null;
        }
        toast((err && err.message) || 'Something went wrong.', 'error');
        return null;
      }
    },
    [refresh, navigate, toast]
  );
}

// ---------------------------------------------------------------------------
// Guest chrome (setup / login / offline)
// ---------------------------------------------------------------------------

export function GuestShell({ serverName, children }) {
  const [pref, setPref] = useTheme();
  return (
    <div className="guest">
      <header className="guest-bar">
        <Link className="guest-brand" to="/">
          <BrandMark />
          <span className="brand-name">{serverName || 'Page Snap Server'}</span>
        </Link>
        <ThemeSwitch pref={pref} onChange={setPref} />
      </header>
      <main className="guest-main" id="main">
        {children}
      </main>
      <Credit className="guest-credit" />
    </div>
  );
}

export function BootScreen({ label = 'Loading…' }) {
  return (
    <div className="boot-screen">
      <span className="spinner" aria-hidden="true" />
      {label}
    </div>
  );
}

// ---------------------------------------------------------------------------
// First-run setup: admin email + password
// ---------------------------------------------------------------------------

export function SetupPage() {
  const { setSession } = useAuth();
  const navigate = useNavigate();
  const toast = useToast();
  const [form, setForm] = useState({ email: '', password: '', confirm: '' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useTitle('Set up');

  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }));

  const submit = async (e) => {
    e.preventDefault();
    if (busy) return;
    setError('');
    if (!form.email.trim()) {
      setError('Enter your email address.');
      return;
    }
    if (form.password.length < 8) {
      setError('Use at least 8 characters for the password.');
      return;
    }
    if (form.password !== form.confirm) {
      setError('The two passwords do not match.');
      return;
    }
    setBusy(true);
    try {
      const res = await api('setup', { method: 'POST', body: form });
      applySession(setSession, res.session);
      toast.flash(res.flash);
      navigate('/files', { replace: true });
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <GuestShell>
      <section className="card guest-card" aria-labelledby="setup-title">
        <div className="guest-head">
          <BrandMark />
          <h1 className="guest-title" id="setup-title">
            Set up your server
          </h1>
          <p className="guest-desc">Create the admin account. Your email identifies you at sign-in; your password protects every file, share link and linked phone.</p>
        </div>
        <form className="form-grid" onSubmit={submit}>
          {error ? (
            <div className="alert alert-error form-error" role="alert">
              <Icon name="circle-alert" />
              <div className="alert-body">{error}</div>
            </div>
          ) : null}
          <div className="field">
            <label className="label" htmlFor="email">
              Admin email
            </label>
            <input className="input" type="email" id="email" name="email" autoComplete="email" inputMode="email" maxLength={254} required autoFocus value={form.email} onChange={set('email')} placeholder="you@example.com" />
            <p className="hint">Used to sign in, together with your password. Only the admin sees it.</p>
          </div>
          <div className="field">
            <label className="label" htmlFor="password">
              Admin password
            </label>
            <input className="input" type="password" id="password" name="password" autoComplete="new-password" minLength={8} required value={form.password} onChange={set('password')} />
            <p className="hint">At least 8 characters. Stored only as a secure password hash in the local database.</p>
          </div>
          <div className="field">
            <label className="label" htmlFor="confirm">
              Confirm password
            </label>
            <input className="input" type="password" id="confirm" name="confirm" autoComplete="new-password" minLength={8} required value={form.confirm} onChange={set('confirm')} />
          </div>
          <SubmitButton busy={busy} className="btn btn-primary btn-block">
            Create admin account
          </SubmitButton>
        </form>
        <div className="guest-foot-stack">
          <p className="guest-foot">
            <Icon name="shield" />
            <span>Repeated wrong passwords lock sign-in automatically. Files and the database stay on this machine.</span>
          </p>
        </div>
      </section>
    </GuestShell>
  );
}

// ---------------------------------------------------------------------------
// Login: email + password, with a live lockout countdown
// ---------------------------------------------------------------------------

export function LoginPage() {
  const { session, setSession } = useAuth();
  const navigate = useNavigate();
  const toast = useToast();
  const [params] = useSearchParams();
  const next = safeNext(params.get('next'));
  const emailRequired = session ? session.emailRequired !== false : true;

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [retry, setRetry] = useState(0);
  useTitle('Sign in');

  useEffect(() => {
    if (retry <= 0) return undefined;
    const timer = window.setTimeout(() => setRetry((s) => Math.max(0, s - 1)), 1000);
    return () => window.clearTimeout(timer);
  }, [retry]);

  const locked = retry > 0;
  const shownError = locked ? retryMessage(retry) : error;

  const submit = async (e) => {
    e.preventDefault();
    if (busy || locked) return;
    setBusy(true);
    setError('');
    try {
      const res = await api('login', { method: 'POST', body: { email: emailRequired ? email : '', password } });
      applySession(setSession, res.session);
      toast.flash(res.flash);
      navigate(next, { replace: true });
    } catch (err) {
      setError(err.message);
      if (err.data && Number(err.data.retry_after) > 0) setRetry(Number(err.data.retry_after));
      setPassword('');
    } finally {
      setBusy(false);
    }
  };

  return (
    <GuestShell>
      <section className="card guest-card" aria-labelledby="login-title">
        <div className="guest-head">
          <BrandMark />
          <h1 className="guest-title" id="login-title">
            Welcome back
          </h1>
          <p className="guest-desc">{emailRequired ? 'Sign in with the admin email and password to open this Page Snap server.' : 'Sign in with the admin password to open this Page Snap server.'}</p>
        </div>
        <form className="form-grid" onSubmit={submit}>
          {shownError ? (
            <div className="alert alert-error form-error" role="alert">
              <Icon name="circle-alert" />
              <div className="alert-body">
                {shownError}
                {locked ? <span className="retry-count"> ({retry}s)</span> : null}
              </div>
            </div>
          ) : null}
          {!emailRequired ? (
            <div className="alert alert-warning" role="alert">
              <Icon name="mail" />
              <div className="alert-body">
                <div className="alert-title">No admin email on this server yet</div>
                <div className="alert-desc">Sign in with your password, then add an email in Settings → Admin account so the account is tied to your identity.</div>
              </div>
            </div>
          ) : null}
          {emailRequired ? (
            <div className="field">
              <label className="label" htmlFor="email">
                Email
              </label>
              <input className="input" type="email" id="email" name="email" autoComplete="username" inputMode="email" maxLength={254} required autoFocus value={email} onChange={(e) => setEmail(e.target.value)} placeholder="you@example.com" />
            </div>
          ) : null}
          <div className="field">
            <label className="label" htmlFor="password">
              Password
            </label>
            <input className="input" type="password" id="password" name="password" autoComplete="current-password" required autoFocus={!emailRequired} value={password} onChange={(e) => setPassword(e.target.value)} />
          </div>
          <SubmitButton busy={busy} className="btn btn-primary btn-block" disabled={locked}>
            Sign in
          </SubmitButton>
        </form>
        <div className="guest-foot-stack">
          <p className="guest-foot">
            <Icon name="lock" />
            <span>Private by default. Only you can open this server.</span>
          </p>
        </div>
      </section>
    </GuestShell>
  );
}
