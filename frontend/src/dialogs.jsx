import React, { useEffect, useState } from 'react';
import { api } from './api';
import { Dialog, DialogHeader, Icon, SubmitButton, useToast } from './ui';

export function FormError({ error }) {
  if (!error) return null;
  return (
    <div className="alert alert-error form-error" role="alert">
      <Icon name="circle-alert" />
      <div className="alert-body">{error}</div>
    </div>
  );
}

/**
 * Generic confirmation dialog. onConfirm may throw / reject; the error message
 * is shown inside the dialog and the dialog stays open.
 */
export function ConfirmDialog({ open, title, desc, confirmLabel = 'Confirm', danger = false, onConfirm, onClose }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => {
    if (open) {
      setBusy(false);
      setError('');
    }
  }, [open]);
  const submit = async (e) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      await onConfirm();
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };
  const titleId = 'confirm-dialog-title';
  return (
    <Dialog open={open} onClose={onClose} className="dialog-sm" labelledBy={titleId}>
      {open ? (
        <>
          <DialogHeader id={titleId} title={title} desc={desc} onClose={onClose} />
          <form className="dialog-form" onSubmit={submit}>
            <div className="dialog-body">
              <FormError error={error} />
            </div>
            <div className="dialog-footer">
              <button type="button" className="btn btn-outline" onClick={onClose} disabled={busy}>
                Cancel
              </button>
              <SubmitButton busy={busy} className={danger ? 'btn btn-destructive' : 'btn btn-primary'}>
                {confirmLabel}
              </SubmitButton>
            </div>
          </form>
        </>
      ) : null}
    </Dialog>
  );
}

export function ShareDialog({ file, onClose, onCreated }) {
  const toast = useToast();
  const [expiry, setExpiry] = useState('86400');
  const [customValue, setCustomValue] = useState('36');
  const [customUnit, setCustomUnit] = useState('hours');
  const [maxDownloads, setMaxDownloads] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const fileId = file ? file.id : null;

  useEffect(() => {
    if (fileId == null) return;
    setExpiry('86400');
    setCustomValue('36');
    setCustomUnit('hours');
    setMaxDownloads('');
    setNote('');
    setError('');
    setBusy(false);
  }, [fileId]);

  const submit = async (e) => {
    e.preventDefault();
    if (busy || !file) return;
    setBusy(true);
    setError('');
    try {
      const res = await api('shares/create', {
        method: 'POST',
        body: { file_id: file.id, expiry, custom_value: customValue, custom_unit: customUnit, max_downloads: maxDownloads, note },
      });
      toast.flash(res.flash);
      onCreated(res.share);
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };

  return (
    <Dialog open={!!file} onClose={onClose} labelledBy="share-dialog-title">
      {file ? (
        <>
          <DialogHeader
            id="share-dialog-title"
            title="Create share link"
            desc={
              <>
                Anyone with the link can download “<strong>{file.name}</strong>” until it expires. It stays private otherwise.
              </>
            }
            onClose={onClose}
          />
          <form className="dialog-form" onSubmit={submit}>
            <div className="dialog-body">
              <FormError error={error} />
              <div className="field">
                <label className="label" htmlFor="share-expiry">
                  Link expires
                </label>
                <select className="select" id="share-expiry" value={expiry} onChange={(e) => setExpiry(e.target.value)}>
                  <option value="3600">After 1 hour</option>
                  <option value="21600">After 6 hours</option>
                  <option value="86400">After 24 hours</option>
                  <option value="604800">After 7 days</option>
                  <option value="2592000">After 30 days</option>
                  <option value="custom">Custom…</option>
                </select>
              </div>
              {expiry === 'custom' ? (
                <div className="form-row">
                  <div className="field">
                    <label className="label" htmlFor="share-custom-value">
                      Custom duration
                    </label>
                    <input className="input" type="number" id="share-custom-value" min="1" max="3660" step="1" value={customValue} onChange={(e) => setCustomValue(e.target.value)} inputMode="numeric" />
                  </div>
                  <div className="field">
                    <label className="label" htmlFor="share-custom-unit">
                      Unit
                    </label>
                    <select className="select" id="share-custom-unit" value={customUnit} onChange={(e) => setCustomUnit(e.target.value)}>
                      <option value="minutes">Minutes</option>
                      <option value="hours">Hours</option>
                      <option value="days">Days</option>
                    </select>
                  </div>
                </div>
              ) : null}
              <div className="form-row">
                <div className="field">
                  <label className="label" htmlFor="share-max-downloads">
                    Download limit <span className="optional">optional</span>
                  </label>
                  <input className="input" type="number" id="share-max-downloads" min="1" max="100000" step="1" placeholder="Unlimited" inputMode="numeric" value={maxDownloads} onChange={(e) => setMaxDownloads(e.target.value)} />
                </div>
                <div className="field">
                  <label className="label" htmlFor="share-note">
                    Note <span className="optional">optional</span>
                  </label>
                  <input className="input" type="text" id="share-note" maxLength="120" placeholder="e.g. For Rahim" autoComplete="off" value={note} onChange={(e) => setNote(e.target.value)} />
                </div>
              </div>
              <p className="hint">The link stops working at the expiry time, when the download limit is reached, or as soon as you revoke it. Notes are only visible to you.</p>
            </div>
            <div className="dialog-footer">
              <button type="button" className="btn btn-outline" onClick={onClose} disabled={busy}>
                Cancel
              </button>
              <SubmitButton busy={busy}>Create link</SubmitButton>
            </div>
          </form>
        </>
      ) : null}
    </Dialog>
  );
}

export function RenameFileDialog({ file, onClose, onDone }) {
  const toast = useToast();
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => {
    if (file) {
      setName(file.name || '');
      setError('');
      setBusy(false);
    }
  }, [file && file.id]);
  const submit = async (e) => {
    e.preventDefault();
    if (busy || !file) return;
    setBusy(true);
    setError('');
    try {
      const res = await api('files/' + file.id + '/rename', { method: 'POST', body: { name } });
      toast.flash(res.flash);
      onDone(res);
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };
  return (
    <Dialog open={!!file} onClose={onClose} className="dialog-sm" labelledBy="rename-title">
      {file ? (
        <>
          <DialogHeader id="rename-title" title="Rename file" desc="Change the name shown in the library. The file itself stays the same." onClose={onClose} />
          <form className="dialog-form" onSubmit={submit}>
            <div className="dialog-body">
              <FormError error={error} />
              <div className="field">
                <label className="label" htmlFor="rename-input">
                  File name
                </label>
                <input className="input" id="rename-input" maxLength="140" required autoComplete="off" spellCheck="false" value={name} onChange={(e) => setName(e.target.value)} />
              </div>
            </div>
            <div className="dialog-footer">
              <button type="button" className="btn btn-outline" onClick={onClose} disabled={busy}>
                Cancel
              </button>
              <SubmitButton busy={busy}>Save name</SubmitButton>
            </div>
          </form>
        </>
      ) : null}
    </Dialog>
  );
}

export function MoveFileDialog({ file, folders, onClose, onDone }) {
  const toast = useToast();
  const [folder, setFolder] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => {
    if (file) {
      setFolder(file.folder || '');
      setError('');
      setBusy(false);
    }
  }, [file && file.id]);
  const submit = async (e) => {
    e.preventDefault();
    if (busy || !file) return;
    setBusy(true);
    setError('');
    try {
      const res = await api('files/' + file.id + '/move', { method: 'POST', body: { folder } });
      toast.flash(res.flash);
      onDone(res);
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };
  return (
    <Dialog open={!!file} onClose={onClose} className="dialog-sm" labelledBy="move-title">
      {file ? (
        <>
          <DialogHeader
            id="move-title"
            title="Move file"
            desc={
              <>
                Choose a new folder for “<strong>{file.name}</strong>”.
              </>
            }
            onClose={onClose}
          />
          <form className="dialog-form" onSubmit={submit}>
            <div className="dialog-body">
              <FormError error={error} />
              <div className="field">
                <label className="label" htmlFor="move-select">
                  Destination folder
                </label>
                <select className="select" id="move-select" value={folder} onChange={(e) => setFolder(e.target.value)}>
                  <option value="">Files (top level)</option>
                  {(folders || []).map((path) => (
                    <option key={path} value={path}>
                      {path.split('/').join(' / ')}
                    </option>
                  ))}
                </select>
              </div>
            </div>
            <div className="dialog-footer">
              <button type="button" className="btn btn-outline" onClick={onClose} disabled={busy}>
                Cancel
              </button>
              <SubmitButton busy={busy}>Move here</SubmitButton>
            </div>
          </form>
        </>
      ) : null}
    </Dialog>
  );
}

export function DeleteFileDialog({ file, onClose, onDone }) {
  const toast = useToast();
  return (
    <ConfirmDialog
      open={!!file}
      title="Delete file"
      desc={
        file ? (
          <>
            “<strong>{file.name}</strong>” will be permanently deleted along with all of its share links. This cannot be undone.
          </>
        ) : (
          ''
        )
      }
      confirmLabel="Delete file"
      danger
      onClose={onClose}
      onConfirm={async () => {
        const res = await api('files/' + file.id + '/delete', { method: 'POST' });
        toast.flash(res.flash);
        onDone(res);
      }}
    />
  );
}

export function RevokeShareDialog({ share, onClose, onDone }) {
  const toast = useToast();
  return (
    <ConfirmDialog
      open={!!share}
      title="Revoke share link"
      desc={
        share ? (
          <>
            Anyone who has the link to “<strong>{share.file_name || share.name || 'this file'}</strong>” will lose access immediately. This cannot be undone.
          </>
        ) : (
          ''
        )
      }
      confirmLabel="Revoke link"
      danger
      onClose={onClose}
      onConfirm={async () => {
        const res = await api('shares/' + share.id + '/revoke', { method: 'POST' });
        toast.flash(res.flash);
        onDone(res);
      }}
    />
  );
}
