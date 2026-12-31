import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Link, Navigate, Outlet, Route, Routes, useLocation, useNavigate, useSearchParams } from 'react-router-dom';

import { api, getBase, initBoot } from './api';
import { AuthProvider, BootScreen, GuestShell, LoginPage, SetupPage, applySession, safeNext, useAuth, useTitle } from './auth';
import { BrandMark, Credit, Icon, ThemeSwitch, ToastProvider, fmtBytes, plural, useTheme } from './ui';
import { FilesPage, FilePage } from './pages/Files';
import { SharesPage } from './pages/Shares';
import { PhonesPage } from './pages/Phones';
import { CodesPage } from './pages/Codes';
import { SettingsPage } from './pages/Settings';

// Base path ('' at the root, '/pc_app' in a sub folder) is printed by PHP in
// a JSON block; React Router runs in history mode under that basename, so all
// navigation uses the History API and never reloads the page.
let boot = {};
try {
  boot = JSON.parse(document.getElementById('pagesnap-boot').textContent || '{}');
} catch (err) {
  boot = {};
}
initBoot({ base: boot.base || '', csrf: '' });

function OfflineScreen({ message }) {
  return (
    <GuestShell>
      <section className="card guest-card guest-card-center">
        <div className="empty-icon">
          <Icon name="alert-triangle" />
        </div>
        <h1 className="guest-title">Cannot reach the server</h1>
        <p className="muted guest-desc">{message || 'The server did not answer. Check that it is running, then try again.'}</p>
        <button type="button" className="btn btn-outline" onClick={() => window.location.reload()}>
          <Icon name="refresh" />
          Try again
        </button>
      </section>
    </GuestShell>
  );
}

function HomeRedirect() {
  const { session } = useAuth();
  if (!session) return <BootScreen />;
  if (session.offline) return <OfflineScreen message={session.offline} />;
  if (!session.adminExists) return <Navigate to="/setup" replace />;
  if (!session.authenticated) return <Navigate to="/login" replace />;
  return <Navigate to="/files" replace />;
}

function SetupRoute() {
  const { session } = useAuth();
  if (!session) return <BootScreen />;
  if (session.offline) return <OfflineScreen message={session.offline} />;
  if (session.adminExists) return <Navigate to={session.authenticated ? '/files' : '/login'} replace />;
  return <SetupPage />;
}

function LoginRoute() {
  const { session } = useAuth();
  const [params] = useSearchParams();
  if (!session) return <BootScreen />;
  if (session.offline) return <OfflineScreen message={session.offline} />;
  if (!session.adminExists) return <Navigate to="/setup" replace />;
  if (session.authenticated) return <Navigate to={safeNext(params.get('next'))} replace />;
  return <LoginPage />;
}

function RequireAuth() {
  const { session } = useAuth();
  const location = useLocation();
  if (!session) return <BootScreen />;
  if (session.offline) return <OfflineScreen message={session.offline} />;
  if (!session.adminExists) return <Navigate to="/setup" replace />;
  if (!session.authenticated) {
    const next = encodeURIComponent(location.pathname + location.search);
    return <Navigate to={'/login?next=' + next} replace />;
  }
  return <Outlet />;
}

const NAV = [
  ['files', '/files', 'Files', 'folder'],
  ['shares', '/shares', 'Shares', 'link'],
  ['phones', '/phones', 'Phones', 'smartphone'],
  ['codes', '/codes', 'Codes', 'barcode'],
  ['settings', '/settings', 'Settings', 'settings'],
];

function AppLayout() {
  const { session, refresh, setSession } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const [pref, setPref] = useTheme();
  const [open, setOpen] = useState(false);

  useEffect(() => {
    setOpen(false);
  }, [location.pathname, location.search]);

  useEffect(() => {
    if (!open) return undefined;
    const onKey = (e) => {
      if (e.key === 'Escape') setOpen(false);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open]);

  // Every page knows where it is; keep the document title in sync too.
  const logout = async () => {
    try {
      await api('logout', { method: 'POST' });
    } catch (err) {
      /* already signed out */
    }
    await refresh();
    navigate('/login', { replace: true });
  };

  const isActive = (key) => {
    const p = location.pathname;
    if (key === 'files') return p === '/files' || p.startsWith('/files/');
    return p === '/' + key;
  };
  const stats = session.stats || { files: 0, bytes: 0 };
  const failures = session.securityFailures || [];

  return (
    <div className={'app-shell' + (open ? ' sidebar-open' : '')} id="app-shell">
      <aside className="sidebar" id="sidebar" aria-label="Main navigation">
        <div className="sidebar-header">
          <BrandMark />
          <span className="brand-text">
            <span className="brand-name" title={session.serverName}>
              {session.serverName || 'Page Snap Server'}
            </span>
            <span className="brand-sub">Self-hosted · private</span>
          </span>
        </div>
        <nav className="sidebar-nav">
          {NAV.map(([key, to, label, icon]) => (
            <Link key={key} className={'nav-item' + (isActive(key) ? ' is-active' : '')} to={to} aria-current={isActive(key) ? 'page' : undefined}>
              <Icon name={icon} />
              <span>{label}</span>
            </Link>
          ))}
        </nav>
        <div className="sidebar-footer">
          <div className="storage-line">
            <Icon name="shield" />
            <span>
              {stats.files} {plural(stats.files, 'file', 'files')} · {fmtBytes(stats.bytes)}
            </span>
          </div>
          <button type="button" className="logout-btn" onClick={logout}>
            <Icon name="log-out" />
            <span>Sign out</span>
          </button>
        </div>
      </aside>
      <div className="sidebar-backdrop" onClick={() => setOpen(false)} />
      <div className="app-main">
        <header className="topbar">
          <div className="topbar-inner">
            <button type="button" className="btn btn-ghost btn-icon topbar-menu" onClick={() => setOpen(true)} aria-label="Open navigation" aria-controls="sidebar" aria-expanded={open ? 'true' : 'false'}>
              <Icon name="menu" />
            </button>
            <span className="topbar-brand">
              <BrandMark />
              <span className="brand-name">{session.serverName || 'Page Snap Server'}</span>
            </span>
            <div className="topbar-storage">
              <Icon name="shield" />
              <span>
                {stats.files} {plural(stats.files, 'file', 'files')} · {fmtBytes(stats.bytes)}
              </span>
            </div>
            <div className="topbar-spacer" />
            <div className="topbar-actions">
              <ThemeSwitch pref={pref} onChange={setPref} />
              <span className="topbar-divider" aria-hidden="true" />
              <button type="button" className="logout-btn topbar-logout" onClick={logout}>
                <Icon name="log-out" />
                <span>Sign out</span>
              </button>
            </div>
          </div>
        </header>
        <main className="page" id="main">
          {!session.emailRequired ? (
            <div className="alert alert-warning" role="alert">
              <Icon name="mail" />
              <div className="alert-body">
                <div className="alert-title">Add an admin email</div>
                <div className="alert-desc">
                  This server still signs in with a password only. Add your email in <Link to="/settings">Settings → Admin account</Link> so the account is tied to your identity.
                </div>
              </div>
            </div>
          ) : null}
          {failures.length > 0 ? (
            <div className="alert alert-error" role="alert">
              <Icon name="alert-triangle" />
              <div className="alert-body">
                <div className="alert-title">Security warning: private files are reachable from the web</div>
                <div className="alert-desc">
                  The last web-server check could download {failures.map((r) => r.label + ' (' + r.path + ')').join(', ')}. Fix the web-server rules, then run the check again in <Link to="/settings">Settings</Link>.
                </div>
              </div>
            </div>
          ) : null}
          <Outlet context={{ refreshSession: refresh }} />
        </main>
        <footer className="app-footer">
          <Credit />
        </footer>
      </div>
    </div>
  );
}

function NotFoundPage() {
  useTitle('Page not found');
  return (
    <div className="empty">
      <div className="empty-icon">
        <Icon name="alert-triangle" />
      </div>
      <h2 className="empty-title">Page not found</h2>
      <p className="empty-desc">The page you are looking for does not exist or has moved.</p>
      <div className="empty-actions">
        <Link className="btn btn-primary" to="/files">
          <Icon name="folder" />
          Back to files
        </Link>
      </div>
    </div>
  );
}

function App() {
  return (
    <BrowserRouter basename={getBase() || '/'}>
      <ToastProvider>
        <AuthProvider>
          <Routes>
            <Route path="/" element={<HomeRedirect />} />
            <Route path="/setup" element={<SetupRoute />} />
            <Route path="/login" element={<LoginRoute />} />
            <Route element={<RequireAuth />}>
              <Route element={<AppLayout />}>
                <Route path="/files" element={<FilesPage />} />
                <Route path="/files/:id" element={<FilePage />} />
                <Route path="/shares" element={<SharesPage />} />
                <Route path="/phones" element={<PhonesPage />} />
                <Route path="/codes" element={<CodesPage />} />
                <Route path="/settings" element={<SettingsPage />} />
                <Route path="*" element={<NotFoundPage />} />
              </Route>
            </Route>
          </Routes>
        </AuthProvider>
      </ToastProvider>
    </BrowserRouter>
  );
}

createRoot(document.getElementById('root')).render(<App />);
