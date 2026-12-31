import React, { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { api, asset } from '../api';
import { useAuth, useTitle } from '../auth';
import { Credit, Icon, SubmitButton, Time, fmtBytes, fromUnix, plural, useToast } from '../ui';
import { FormError } from '../dialogs';

const BADGES = {
  protected: ['badge-success', 'Blocked'],
  exposed: ['badge-destructive', 'Reachable'],
  unknown: ['badge-warning', 'Not verified'],
};

function SecurityCard({ security, onRerun, busy }) {
  const counts = { protected: 0, exposed: 0, unknown: 0 };
  (security.results || []).forEach((row) => {
    counts[row.state] = (counts[row.state] || 0) + 1;
  });
  return (
    <section className="card" id="security">
      <div className="card-header">
        <h2 className="card-title">Security check</h2>
        <p className="card-description">
          The server asks its own web address for the files that must never be public. Every path below has to be blocked. nginx ignores <code>.htaccess</code>, so run this again after any web-server change.
        </p>
      </div>
      <div className="card-content">
        {counts.exposed > 0 ? (
          <div className="alert alert-error" role="alert">
            <Icon name="alert-triangle" />
            <div className="alert-body">
              <div className="alert-title">Private files are reachable from the web</div>
              <div className="alert-desc">
                Fix the web-server rules before using this address. On Apache/LiteSpeed check that the hidden <code>.htaccess</code> files were uploaded with the app; on nginx apply <code>nginx.conf.example</code>; with <code>php -S</code> always start the server with <code>router.php</code>.
              </div>
            </div>
          </div>
        ) : counts.unknown > 0 ? (
          <div className="alert alert-warning" role="alert">
            <Icon name="alert-triangle" />
            <div className="alert-body">
              <div className="alert-title">Some paths could not be verified</div>
              <div className="alert-desc">The server could not get a usable answer from its own address. Open the paths below in a browser: each one must show 403, 404 or the app’s “Page not found” page.</div>
            </div>
          </div>
        ) : (
          <div className="alert alert-success" role="status">
            <Icon name="shield" />
            <div className="alert-body">
              <div className="alert-title">Every private path is blocked</div>
              <div className="alert-desc">The database, uploads, code and tests all refuse web requests.</div>
            </div>
          </div>
        )}
        <div className="security-rows">
          {(security.results || []).map((row) => {
            const badge = BADGES[row.state] || ['badge-muted', row.state];
            return (
              <div className="security-row" key={row.id}>
                <div className="security-row-head">
                  <div>
                    <span className="security-label">{row.label}</span>
                    <span className="mono security-path">{row.path}</span>
                  </div>
                  <span className={'badge ' + badge[0]}>{badge[1]}</span>
                </div>
                <span className="security-detail">{row.detail}</span>
              </div>
            );
          })}
        </div>
        <div className="security-actions">
          <button type="button" className={'btn btn-outline' + (busy ? ' is-loading' : '')} onClick={onRerun} disabled={busy}>
            <span className="btn-spinner" />
            <Icon name="refresh" />
            Run check again
          </button>
          <span className="hint">
            Last checked <Time value={fromUnix(security.at)} mode="relative" />.
          </span>
        </div>
      </div>
    </section>
  );
}

export function SettingsPage() {
  useTitle('Settings');
  const toast = useToast();
  const navigate = useNavigate();
  const { refresh } = useAuth();

  const [data, setData] = useState(null);
  const [error, setError] = useState('');

  // Server settings form
  const [serverName, setServerName] = useState('');
  const [publicUrl, setPublicUrl] = useState('');
  const [uploadFolder, setUploadFolder] = useState('');
  const [savingServer, setSavingServer] = useState(false);
  const [serverError, setServerError] = useState('');

  // Security check
  const [security, setSecurity] = useState(null);
  const [checking, setChecking] = useState(false);

  // Admin account forms
  const [adminEmail, setAdminEmail] = useState('');
  const [emailRequired, setEmailRequired] = useState(true);
  const [newEmail, setNewEmail] = useState('');
  const [emailPassword, setEmailPassword] = useState('');
  const [emailBusy, setEmailBusy] = useState(false);
  const [emailError, setEmailError] = useState('');
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [passwordBusy, setPasswordBusy] = useState(false);
  const [passwordError, setPasswordError] = useState('');

  const load = useCallback(async () => {
    try {
      const res = await api('settings');
      setData(res);
      setSecurity(res.security);
      setAdminEmail(res.adminEmail || '');
      setEmailRequired(res.adminEmail !== undefined ? res.adminEmail !== '' : true);
      setServerName(res.settings.serverName);
      setPublicUrl(res.settings.publicUrl);
      setUploadFolder(res.settings.uploadFolder);
      setError('');
    } catch (err) {
      if (err.status === 401) {
        await refresh();
        navigate('/login', { replace: true });
        return;
      }
      setError(err.message);
    }
  }, [refresh, navigate]);

  useEffect(() => {
    load();
  }, [load]);

  if (!data || !security) {
    return (
      <div className="boot-screen">
        {error ? (
          <>
            <Icon name="alert-triangle" />
            {error}
          </>
        ) : (
          <>
            <span className="spinner" aria-hidden="true" />
            Loading settings…
          </>
        )}
      </div>
    );
  }

  const saveServer = async (e) => {
    e.preventDefault();
    if (savingServer) return;
    setSavingServer(true);
    setServerError('');
    try {
      const res = await api('settings', {
        method: 'POST',
        body: { server_name: serverName, public_url: publicUrl, phone_upload_folder: uploadFolder },
      });
      toast.flash(res.flash);
      await refresh();
      await load();
    } catch (err) {
      setServerError(err.message);
    } finally {
      setSavingServer(false);
    }
  };

  const runCheck = async () => {
    if (checking) return;
    setChecking(true);
    try {
      const res = await api('settings/security', { method: 'POST' });
      setSecurity(res.security);
      toast.flash(res.flash);
      await refresh();
    } catch (err) {
      if (err.status === 401) {
        await refresh();
        navigate('/login', { replace: true });
      } else {
        toast(err.message, 'error');
      }
    } finally {
      setChecking(false);
    }
  };

  const saveEmail = async (e) => {
    e.preventDefault();
    if (emailBusy) return;
    setEmailBusy(true);
    setEmailError('');
    try {
      const res = await api('account/email', { method: 'POST', body: { email: newEmail, current_password: emailPassword } });
      toast.flash(res.flash);
      setAdminEmail(res.adminEmail);
      setEmailRequired(true);
      setNewEmail('');
      setEmailPassword('');
      await refresh();
    } catch (err) {
      setEmailError(err.message);
    } finally {
      setEmailBusy(false);
    }
  };

  const savePassword = async (e) => {
    e.preventDefault();
    if (passwordBusy) return;
    setPasswordBusy(true);
    setPasswordError('');
    try {
      const res = await api('account/password', {
        method: 'POST',
        body: { current_password: currentPassword, new_password: newPassword, confirm_password: confirmPassword },
      });
      toast.flash(res.flash);
      setCurrentPassword('');
      setNewPassword('');
      setConfirmPassword('');
      await refresh();
    } catch (err) {
      setPasswordError(err.message);
    } finally {
      setPasswordBusy(false);
    }
  };

  const addr = data.addr || {};
  const stats = data.stats || { files: 0, folders: 0, bytes: 0 };

  return (
    <>
      <div className="page-head">
        <div className="page-head-text">
          <h1 className="page-title">Settings</h1>
          <p className="page-desc">Server identity, the admin account, the address phones and share links use, and security.</p>
        </div>
      </div>

      <div className="settings-grid">
        <div className="settings-col">
        <section className="card">
          <div className="card-header">
            <h2 className="card-title">Server</h2>
            <p className="card-description">How this server introduces itself to the app and builds share links.</p>
          </div>
          <div className="card-content">
            <form className="form-grid" onSubmit={saveServer}>
              <FormError error={serverError} />
              <div className="field">
                <label className="label" htmlFor="server-name">
                  Server name
                </label>
                <input className="input" id="server-name" maxLength="60" required autoComplete="off" value={serverName} onChange={(e) => setServerName(e.target.value)} />
                <p className="hint">Shown in the Page Snap app when a phone links to this server.</p>
              </div>
              <div className="field">
                <label className="label" htmlFor="public-url">
                  Public base URL <span className="optional">optional</span>
                </label>
                <input className="input mono" id="public-url" value={publicUrl} onChange={(e) => setPublicUrl(e.target.value)} placeholder="http://192.168.1.5:8080" inputMode="url" autoComplete="off" spellCheck="false" />
                <p className="hint">
                  Used for share links and pairing QR codes. Leave empty to use whatever address you opened this page with.
                  {addr.loopback ? ' Right now that is a local-only address — set this to your LAN address so phones can connect.' : ''}
                </p>
              </div>
              <div className="field">
                <label className="label" htmlFor="upload-folder">
                  Phone upload folder
                </label>
                <input className="input" id="upload-folder" maxLength="200" placeholder="Phone Uploads" autoComplete="off" value={uploadFolder} onChange={(e) => setUploadFolder(e.target.value)} />
                <p className="hint">Folder where scans from linked phones are saved. Leave empty for the top level. Missing folders are created automatically.</p>
              </div>
              <div>
                <SubmitButton busy={savingServer}>Save settings</SubmitButton>
              </div>
            </form>
          </div>
        </section>

        <SecurityCard security={security} onRerun={runCheck} busy={checking} />
        </div>

        <div className="settings-col">
        <section className="card" id="account">
          <div className="card-header">
            <h2 className="card-title">Admin account</h2>
            <p className="card-description">The email identifies you at sign-in. Changing the password signs out any other browser sessions; both changes need your current password.</p>
          </div>
          <div className="card-content">
            <dl className="info-rows">
              <div className="info-row">
                <dt>Admin email</dt>
                <dd>{adminEmail || <span className="hint">Not set yet</span>}</dd>
              </div>
            </dl>

            {!emailRequired ? (
              <div className="alert alert-warning form-alert" role="alert">
                <Icon name="mail" />
                <div className="alert-body">
                  <div className="alert-title">Add an admin email</div>
                  <div className="alert-desc">This server was set up before admin emails existed and still signs in with the password alone. Add your email below so the account is tied to your identity.</div>
                </div>
              </div>
            ) : null}

            <form className="form-grid form-block" onSubmit={saveEmail}>
              <h3 className="card-subtitle">{adminEmail ? 'Change email' : 'Set admin email'}</h3>
              <FormError error={emailError} />
              <div className="form-row">
                <div className="field">
                  <label className="label" htmlFor="admin-email">
                    New email
                  </label>
                  <input className="input" type="email" id="admin-email" autoComplete="email" inputMode="email" maxLength={254} required placeholder="you@example.com" value={newEmail} onChange={(e) => setNewEmail(e.target.value)} />
                </div>
                <div className="field">
                  <label className="label" htmlFor="email-current-password">
                    Current password
                  </label>
                  <input className="input" type="password" id="email-current-password" autoComplete="current-password" required value={emailPassword} onChange={(e) => setEmailPassword(e.target.value)} />
                </div>
              </div>
              <div>
                <SubmitButton busy={emailBusy} className="btn btn-outline">
                  {adminEmail ? 'Update email' : 'Save email'}
                </SubmitButton>
              </div>
            </form>

            <form className="form-grid form-block" onSubmit={savePassword}>
              <h3 className="card-subtitle">Change password</h3>
              <FormError error={passwordError} />
              <div className="field">
                <label className="label" htmlFor="current-password">
                  Current password
                </label>
                <input className="input" type="password" id="current-password" autoComplete="current-password" required value={currentPassword} onChange={(e) => setCurrentPassword(e.target.value)} />
              </div>
              <div className="form-row">
                <div className="field">
                  <label className="label" htmlFor="new-password">
                    New password
                  </label>
                  <input className="input" type="password" id="new-password" autoComplete="new-password" minLength={8} required value={newPassword} onChange={(e) => setNewPassword(e.target.value)} />
                </div>
                <div className="field">
                  <label className="label" htmlFor="confirm-password">
                    Confirm new password
                  </label>
                  <input className="input" type="password" id="confirm-password" autoComplete="new-password" minLength={8} required value={confirmPassword} onChange={(e) => setConfirmPassword(e.target.value)} />
                </div>
              </div>
              <p className="hint">At least 8 characters. Repeated wrong passwords lock account changes and sign-in automatically for a while.</p>
              <div>
                <SubmitButton busy={passwordBusy}>Update password</SubmitButton>
              </div>
            </form>
          </div>
        </section>

        <section className="card">
          <div className="card-header">
            <h2 className="card-title">Server info</h2>
            <p className="card-description">Handy details for self-hosting and troubleshooting.</p>
          </div>
          <div className="card-content">
            <dl className="info-rows">
              <div className="info-row">
                <dt>Server ID</dt>
                <dd className="mono">{data.settings.serverId}</dd>
              </div>
              <div className="info-row">
                <dt>Detected address</dt>
                <dd className="mono">
                  {addr.host}:{addr.port}
                  {addr.loopback ? ' (local only)' : ''}
                </dd>
              </div>
              <div className="info-row">
                <dt>Library</dt>
                <dd>
                  {stats.files} {plural(stats.files, 'file', 'files')} · {stats.folders} {plural(stats.folders, 'folder', 'folders')} · {fmtBytes(stats.bytes)}
                </dd>
              </div>
              <div className="info-row">
                <dt>Max upload size</dt>
                <dd>{data.maxUploadMb} MB</dd>
              </div>
              <div className="info-row">
                <dt>Data folder</dt>
                <dd className="mono">{data.dataDir}</dd>
              </div>
              <div className="info-row">
                <dt>Version</dt>
                <dd>Page Snap Server {data.version}</dd>
              </div>
            </dl>
          </div>
        </section>

        <section className="card" id="about">
          <div className="card-header">
            <h2 className="card-title">About</h2>
            <p className="card-description">Page Snap Server is self-hosted software from Bluedot Technology Ltd.</p>
          </div>
          <div className="card-content">
            <div className="about-card">
              <img className="about-logo" src={asset('logo-192.png')} alt="Page Snap logo" />
              <div className="about-text">
                <span className="about-title">Page Snap Server {data.version}</span>
                <Credit />
                <span className="hint">Made for the Page Snap app.</span>
              </div>
            </div>
          </div>
        </section>
        </div>
      </div>
    </>
  );
}
