import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import qrcode from 'qrcode-generator';
import { api } from '../api';
import { useAuth, useTitle } from '../auth';
import { CopyButton, Dialog, DialogHeader, Icon, Menu, SubmitButton, Time, useToast } from '../ui';
import { ConfirmDialog, FormError } from '../dialogs';

function isLoopbackHost(host) {
  const h = String(host || '')
    .trim()
    .toLowerCase()
    .replace(/^\[|\]$/g, '');
  return h === '' || h === 'localhost' || h === '::1' || h.startsWith('127.');
}

/** The pairing QR carries the exact payload the Page Snap PC Sync v1 app expects. */
function buildQrSvg(pcId, name, host, port, token, base) {
  const payload = { app: 'pagesnap-pc', v: 1, pcId, name, host, port, token };
  // Sub-folder installs (WAMP /pc_app, cPanel public_html/pagesnap) tell the
  // app where upload and code live; its ping URL is fixed at the host root.
  if (base) {
    payload.upload = base + '/api/v1/upload';
    payload.code = base + '/api/v1/code';
  }
  const bytes = new TextEncoder().encode(JSON.stringify(payload));
  let binary = '';
  for (let i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
  const qr = qrcode(0, 'M');
  qr.addData(binary, 'Byte');
  qr.make();
  return qr.createSvgTag({ cellSize: 6, margin: 4, scalable: true });
}

function LinkPhoneDialog({ open, onClose, onDone }) {
  const [tag, setTag] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => {
    if (open) {
      setTag('');
      setError('');
      setBusy(false);
    }
  }, [open]);
  const submit = async (e) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      const res = await api('phones/create', { method: 'POST', body: { tag } });
      onDone(res);
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };
  return (
    <Dialog open={open} onClose={onClose} className="dialog-sm" labelledBy="link-phone-title">
      {open ? (
        <>
          <DialogHeader
            id="link-phone-title"
            title="Link a phone"
            desc="Name this phone, then scan the QR code it gets with the Page Snap app. Each phone is linked separately with its own tag."
            onClose={onClose}
          />
          <form className="dialog-form" onSubmit={submit}>
            <div className="dialog-body">
              <FormError error={error} />
              <div className="field">
                <label className="label" htmlFor="phone-tag-input">
                  Phone tag
                </label>
                <input className="input" id="phone-tag-input" maxLength="60" required placeholder="e.g. Rahim’s Pixel" autoComplete="off" value={tag} onChange={(e) => setTag(e.target.value)} autoFocus />
                <p className="hint">Shown on files uploaded from this phone. You can change it any time.</p>
              </div>
            </div>
            <div className="dialog-footer">
              <button type="button" className="btn btn-outline" onClick={onClose} disabled={busy}>
                Cancel
              </button>
              <SubmitButton busy={busy}>Create pairing QR</SubmitButton>
            </div>
          </form>
        </>
      ) : null}
    </Dialog>
  );
}

function RenamePhoneDialog({ phone, onClose, onDone }) {
  const toast = useToast();
  const [tag, setTag] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => {
    if (phone) {
      setTag(phone.tag || '');
      setError('');
      setBusy(false);
    }
  }, [phone && phone.id]);
  const submit = async (e) => {
    e.preventDefault();
    if (busy || !phone) return;
    setBusy(true);
    setError('');
    try {
      const res = await api('phones/' + phone.id + '/rename', { method: 'POST', body: { tag } });
      toast.flash(res.flash);
      onDone(res);
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };
  return (
    <Dialog open={!!phone} onClose={onClose} className="dialog-sm" labelledBy="rename-phone-title">
      {phone ? (
        <>
          <DialogHeader id="rename-phone-title" title="Rename phone" desc="The new tag shows on every file this phone uploaded." onClose={onClose} />
          <form className="dialog-form" onSubmit={submit}>
            <div className="dialog-body">
              <FormError error={error} />
              <div className="field">
                <label className="label" htmlFor="rename-phone-input">
                  Phone tag
                </label>
                <input className="input" id="rename-phone-input" maxLength="60" required autoComplete="off" value={tag} onChange={(e) => setTag(e.target.value)} autoFocus />
              </div>
            </div>
            <div className="dialog-footer">
              <button type="button" className="btn btn-outline" onClick={onClose} disabled={busy}>
                Cancel
              </button>
              <SubmitButton busy={busy}>Save tag</SubmitButton>
            </div>
          </form>
        </>
      ) : null}
    </Dialog>
  );
}

function QrDialog({ phone, pairData, onClose, onChanged }) {
  const [host, setHost] = useState('');
  const [port, setPort] = useState('');
  const [status, setStatus] = useState('pending');
  const changedRef = useRef(false);
  const onChangedRef = useRef(onChanged);
  onChangedRef.current = onChanged;
  const phoneId = phone ? phone.id : null;

  useEffect(() => {
    if (!phoneId) return;
    setHost(pairData.host || '');
    setPort(String(pairData.port || ''));
    setStatus(phone ? phone.state : 'pending');
    changedRef.current = false;
  }, [phoneId]);

  // Poll the server while the QR is on screen; a phone turns "linked" on its
  // first authenticated ping after scanning the code.
  useEffect(() => {
    if (!phoneId || status !== 'pending') return undefined;
    let cancelled = false;
    const tick = async () => {
      try {
        const url = pairData.statusUrl.replace('__ID__', String(phoneId));
        const res = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (res.status === 401) {
          if (!cancelled) setStatus('expired');
          return;
        }
        const json = await res.json().catch(() => null);
        if (!json || !json.ok || cancelled) return;
        if (json.state === 'linked') {
          changedRef.current = true;
          setStatus('linked');
          onChangedRef.current();
        } else if (json.state === 'revoked') {
          changedRef.current = true;
          setStatus('revoked');
          onChangedRef.current();
        }
      } catch (err) {
        /* network hiccup: next tick retries */
      }
    };
    const timer = window.setInterval(tick, 2500);
    return () => {
      cancelled = true;
      window.clearInterval(timer);
    };
  }, [phoneId, status]);

  const parsedPort = parseInt(port, 10);
  const validPort = parsedPort > 0 && parsedPort < 65536;
  const loopback = isLoopbackHost(host);

  const qr = useMemo(() => {
    if (!phone) return null;
    const h = String(host || '').trim();
    if (h === '' || !(parsedPort > 0 && parsedPort < 65536)) {
      return { error: 'Enter a server address and a port between 1 and 65535 to draw the QR code.' };
    }
    try {
      return { svg: buildQrSvg(pairData.pcId, pairData.name, h, parsedPort, phone.token, pairData.base) };
    } catch (err) {
      return { error: 'Could not draw the QR code for this address. Check it and try again.' };
    }
  }, [phone && phone.id, phone && phone.token, host, port, pairData.pcId, pairData.name, pairData.base]);

  const handleClose = () => {
    onClose(changedRef.current);
  };

  let statusTitle = 'Waiting for the phone to scan…';
  let statusDesc = 'Keep this dialog open. This updates by itself once the app links to the server.';
  if (status === 'linked') {
    statusTitle = 'Phone linked';
    statusDesc = '“' + (phone ? phone.tag : '') + '” can now send scans to “' + pairData.name + '”.';
  } else if (status === 'revoked') {
    statusTitle = 'Access revoked';
    statusDesc = 'Restore this phone from the list before it can send again.';
  } else if (status === 'expired') {
    statusTitle = 'Session expired';
    statusDesc = 'Sign in again and reopen the QR code to keep polling.';
  }

  return (
    <Dialog open={!!phone} onClose={handleClose} className="dialog-qr" labelledBy="qr-dialog-title">
      {phone ? (
        <>
          <div className="dialog-header">
            <h2 className="dialog-title" id="qr-dialog-title">
              Link “{phone.tag}”
            </h2>
            <p className="dialog-desc">
              In the Page Snap app open <strong>PC Sync</strong> and scan this QR code from a phone on the same Wi-Fi network.
            </p>
            <button type="button" className="dialog-close" onClick={handleClose} aria-label="Close">
              <Icon name="x" />
            </button>
          </div>
          <div className="dialog-body">
            <div className="qr-box" id="qr-box" role="img" aria-label="Pairing QR code">
              {qr && qr.svg ? <div dangerouslySetInnerHTML={{ __html: qr.svg }} /> : <div className="qr-error">{(qr && qr.error) || 'QR generator unavailable.'}</div>}
            </div>
            <div className="qr-meta">
              <div className="field">
                <label className="label" htmlFor="qr-host">
                  Server address
                </label>
                <input className="input mono" id="qr-host" value={host} spellCheck="false" autoCapitalize="off" autoComplete="off" aria-describedby="qr-address-hint" onChange={(e) => setHost(e.target.value)} />
              </div>
              <div className="field">
                <label className="label" htmlFor="qr-port">
                  Port
                </label>
                <input className="input mono" id="qr-port" value={port} inputMode="numeric" autoComplete="off" aria-describedby="qr-address-hint" onChange={(e) => setPort(e.target.value)} />
              </div>
            </div>
            <p className="hint" id="qr-address-hint">
              Using a different address? Edit it here and the QR updates. The phone must be able to reach this address on your network.
            </p>
            <div className={'alert alert-warning qr-warning' + (loopback ? ' is-visible' : '')} id="qr-warning">
              <Icon name="alert-triangle" />
              <div className="alert-body">
                <div className="alert-title">This address only works on this computer</div>
                <div className="alert-desc">Phones cannot reach “localhost”. Enter this computer’s Wi-Fi / LAN address (for example 192.168.1.5) and the port this server runs on, or set a Public base URL in Settings.</div>
              </div>
            </div>
            <div className={'pair-status' + (status === 'linked' ? ' is-linked' : status === 'revoked' ? ' is-revoked' : '')} id="qr-status" role="status" aria-live="polite">
              {status === 'pending' ? <span className="spinner" aria-hidden="true" /> : <Icon name={status === 'linked' ? 'circle-check' : 'circle-alert'} />}
              <div>
                <div className="pair-status-title">{statusTitle}</div>
                <div className="pair-status-desc">{statusDesc}</div>
              </div>
            </div>
            <details className="pair-manual">
              <summary>
                Link manually instead <Icon name="chevron-down" />
              </summary>
              <dl className="pair-manual-body">
                <div className="pair-manual-row">
                  <dt>Address</dt>
                  <dd>
                    <code id="qr-manual-address">{String(host || '').trim()}</code>
                    <CopyButton value={String(host || '').trim()} label="Copy address" title="Copy" />
                  </dd>
                </div>
                <div className="pair-manual-row">
                  <dt>Port</dt>
                  <dd>
                    <code id="qr-manual-port">{validPort ? String(parsedPort) : ''}</code>
                  </dd>
                </div>
                <div className="pair-manual-row">
                  <dt>Pairing code</dt>
                  <dd>
                    <code id="qr-manual-token">{phone.token}</code>
                    <CopyButton value={phone.token} label="Copy pairing code" title="Copy" />
                  </dd>
                </div>
              </dl>
            </details>
          </div>
          <div className="dialog-footer">
            <button type="button" className="btn btn-primary" onClick={handleClose}>
              Done
            </button>
          </div>
        </>
      ) : null}
    </Dialog>
  );
}

export function PhonesPage() {
  useTitle('Phones');
  const [params, setParams] = useSearchParams();
  const navigate = useNavigate();
  const toast = useToast();
  const { refresh } = useAuth();
  const pairParam = Math.max(0, parseInt(params.get('pair') || '0', 10) || 0);

  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [dialog, setDialog] = useState(null);
  const [qrId, setQrId] = useState(0);

  const load = useCallback(async () => {
    try {
      const res = await api('phones' + (pairParam ? '?pair=' + pairParam : ''));
      setData(res);
      setError('');
    } catch (err) {
      if (err.status === 401) {
        await refresh();
        navigate('/login', { replace: true });
        return;
      }
      setError(err.message);
    }
  }, [pairParam, refresh, navigate]);

  useEffect(() => {
    load();
  }, [load]);

  // A freshly created phone arrives as /phones?pair=<id>; open its QR dialog.
  useEffect(() => {
    if (!data || !pairParam || qrId !== 0) return;
    if (data.phones.some((p) => p.id === pairParam)) setQrId(pairParam);
  }, [data, pairParam, qrId]);

  const afterChange = (msgFlash) => {
    setDialog(null);
    if (msgFlash) toast.flash(msgFlash);
    load();
    refresh();
  };

  if (!data) {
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
            Loading phones…
          </>
        )}
      </div>
    );
  }

  const phones = data.phones || [];
  const pairData = data.pairData;
  const qrPhone = qrId ? phones.find((p) => p.id === qrId) || null : null;

  const closeQr = (changed) => {
    setQrId(0);
    if (pairParam) {
      const next = new URLSearchParams(params);
      next.delete('pair');
      setParams(next, { replace: true });
    }
    if (changed) {
      load();
      refresh();
    }
  };

  return (
    <>
      <div className="page-head">
        <div className="page-head-text">
          <h1 className="page-title">Phones</h1>
          <p className="page-desc">Link the Page Snap app by scanning a QR code. Every phone gets its own tag so uploads show where they came from — all phones share the same library, nothing is separated per phone.</p>
        </div>
        <div className="page-actions">
          <button type="button" className="btn btn-primary" onClick={() => setDialog({ type: 'link' })}>
            <Icon name="plus" />
            Link a phone
          </button>
        </div>
      </div>

      <section className="card card-tight steps-card" aria-label="How linking works">
        <div className="card-content">
          <div className="steps">
            <div className="step">
              <span className="step-num">1</span>
              <div>
                <div className="step-title">Create a pairing QR</div>
                <div className="step-desc">Tap “Link a phone” and give it a tag, like “Rahim’s Pixel”.</div>
              </div>
            </div>
            <div className="step">
              <span className="step-num">2</span>
              <div>
                <div className="step-title">Scan it from the app</div>
                <div className="step-desc">Open Page Snap → PC Sync → Scan QR code, with the phone on the same Wi-Fi as this server.</div>
              </div>
            </div>
            <div className="step">
              <span className="step-num">3</span>
              <div>
                <div className="step-title">Scans arrive automatically</div>
                <div className="step-desc">
                  New captures upload as PDF into “{data.uploadFolderLabel}” and are tagged with the phone’s name.
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>

      {phones.length === 0 ? (
        <div className="empty">
          <div className="empty-icon">
            <Icon name="smartphone" />
          </div>
          <h2 className="empty-title">No phones linked yet</h2>
          <p className="empty-desc">Create a pairing QR code and scan it with the Page Snap app. You can link as many phones as you like — each one gets its own tag.</p>
          <div className="empty-actions">
            <button type="button" className="btn btn-primary" onClick={() => setDialog({ type: 'link' })}>
              <Icon name="qr" />
              Link a phone
            </button>
          </div>
        </div>
      ) : (
        <div className="phone-grid">
          {phones.map((phone) => {
            const state = phone.state;
            return (
              <article className="card phone-card" key={phone.id} aria-label={'Phone ' + phone.tag}>
                <div className="phone-head">
                  <span className="phone-icon">
                    <Icon name="smartphone" />
                  </span>
                  <div className="phone-title">
                    <h2 className="phone-name">{phone.tag}</h2>
                    <div className="phone-meta">
                      <div className="inline">
                        <span className={'status-inline is-' + state}>
                          <span className={'dot ' + phone.dotClass} />
                          {phone.badgeLabel}
                        </span>
                        {state === 'linked' && phone.last_seen_at ? (
                          <span>
                            Last seen <Time value={phone.last_seen_at} mode="relative" />
                          </span>
                        ) : state === 'pending' ? (
                          <span>Not scanned yet</span>
                        ) : null}
                      </div>
                      {state === 'pending' ? (
                        <div className="inline">
                          Pairing created <Time value={phone.created_at} mode="relative" />
                        </div>
                      ) : (
                        <div className="inline">
                          <Link to={'/files?phone=' + phone.id}>
                            {phone.file_count} {Number(phone.file_count) === 1 ? 'file' : 'files'}
                          </Link>
                          <span>·</span>
                          <span>
                            {phone.linked_at ? 'Linked ' : 'Created '}
                            <Time value={phone.linked_at || phone.created_at} mode="relative" />
                          </span>
                        </div>
                      )}
                      {state === 'linked' && phone.last_ip ? <div className="inline mono">{phone.last_ip}</div> : null}
                    </div>
                  </div>
                </div>
                <div className="phone-actions">
                  <div className="phone-actions-main">
                    <button type="button" className="btn btn-outline btn-sm" data-pair-open={phone.id} onClick={() => setQrId(phone.id)}>
                      <Icon name="qr" />
                      {state === 'pending' ? 'Show pairing QR' : 'Show QR'}
                    </button>
                    {state === 'revoked' ? (
                      <button type="button" className="btn btn-outline btn-sm" onClick={() => setDialog({ type: 'restore', phone })}>
                        <Icon name="refresh" />
                        Restore
                      </button>
                    ) : null}
                  </div>
                  <Menu label={'Actions for ' + phone.tag}>
                    {(close) => (
                      <>
                        <button
                          type="button"
                          className="menu-item"
                          role="menuitem"
                          onClick={() => {
                            close();
                            setDialog({ type: 'rename', phone });
                          }}
                        >
                          <Icon name="pencil" />
                          Rename tag
                        </button>
                        {state === 'revoked' ? (
                          <button
                            type="button"
                            className="menu-item"
                            role="menuitem"
                            onClick={() => {
                              close();
                              setDialog({ type: 'restore', phone });
                            }}
                          >
                            <Icon name="refresh" />
                            Restore access
                          </button>
                        ) : (
                          <button
                            type="button"
                            className="menu-item menu-item-danger"
                            role="menuitem"
                            onClick={() => {
                              close();
                              setDialog({ type: 'revoke', phone });
                            }}
                          >
                            <Icon name="ban" />
                            Revoke access
                          </button>
                        )}
                        <div className="menu-sep" />
                        <button
                          type="button"
                          className="menu-item menu-item-danger"
                          role="menuitem"
                          onClick={() => {
                            close();
                            setDialog({ type: 'delete', phone });
                          }}
                        >
                          <Icon name="trash" />
                          Remove phone
                        </button>
                      </>
                    )}
                  </Menu>
                </div>
              </article>
            );
          })}
        </div>
      )}

      <LinkPhoneDialog
        open={!!dialog && dialog.type === 'link'}
        onClose={() => setDialog(null)}
        onDone={(res) => {
          setDialog(null);
          setQrId(res.pairId);
          navigate('/phones?pair=' + res.pairId);
          load();
          refresh();
        }}
      />

      <QrDialog
        phone={qrPhone}
        pairData={pairData}
        onClose={closeQr}
        onChanged={() => {
          load();
          refresh();
        }}
      />

      <RenamePhoneDialog phone={dialog && dialog.type === 'rename' ? dialog.phone : null} onClose={() => setDialog(null)} onDone={afterChange} />

      <ConfirmDialog
        open={!!dialog && (dialog.type === 'revoke' || dialog.type === 'restore' || dialog.type === 'delete')}
        title={dialog && dialog.type === 'revoke' ? 'Revoke access' : dialog && dialog.type === 'restore' ? 'Restore access' : 'Remove phone'}
        desc={
          dialog && dialog.phone ? (
            dialog.type === 'revoke' ? (
              <>
                “<strong>{dialog.phone.tag}</strong>” will stop being able to send scans or codes. Its files stay in the library, and you can restore access later.
              </>
            ) : dialog.type === 'restore' ? (
              <>
                “<strong>{dialog.phone.tag}</strong>” will be able to send scans and codes again with its existing pairing.
              </>
            ) : (
              <>
                “<strong>{dialog.phone.tag}</strong>” will be unlinked and its pairing code deleted. Files it uploaded stay in the library with their tag. This cannot be undone.
              </>
            )
          ) : (
            ''
          )
        }
        confirmLabel={dialog && dialog.type === 'revoke' ? 'Revoke access' : dialog && dialog.type === 'restore' ? 'Restore access' : 'Remove phone'}
        danger={!!dialog && dialog.type !== 'restore'}
        onClose={() => setDialog(null)}
        onConfirm={async () => {
          const res = await api('phones/' + dialog.phone.id + '/' + dialog.type, { method: 'POST' });
          afterChange(res.flash);
        }}
      />
    </>
  );
}
