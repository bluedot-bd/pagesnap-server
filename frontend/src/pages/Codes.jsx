import React, { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api } from '../api';
import { useAuth, useTitle } from '../auth';
import { CopyButton, Icon, Time, plural, useToast } from '../ui';
import { ConfirmDialog } from '../dialogs';

export function CodesPage() {
  useTitle('Codes');
  const navigate = useNavigate();
  const { refresh } = useAuth();
  const toast = useToast();
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [dialog, setDialog] = useState(null);
  const [clearing, setClearing] = useState(false);

  const load = useCallback(async () => {
    try {
      const res = await api('codes');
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
  }, [refresh, navigate]);

  useEffect(() => {
    load();
  }, [load]);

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
            Loading codes…
          </>
        )}
      </div>
    );
  }

  const codes = data.codes || [];

  const clearAll = async () => {
    if (clearing) return;
    setClearing(true);
    try {
      const res = await api('codes/clear', { method: 'POST' });
      toast.flash(res.flash);
      await load();
    } catch (err) {
      if (err.status === 401) {
        await refresh();
        navigate('/login', { replace: true });
      } else {
        toast(err.message, 'error');
      }
    } finally {
      setClearing(false);
    }
  };

  return (
    <>
      <div className="page-head">
        <div className="page-head-text">
          <h1 className="page-title">Codes</h1>
          <p className="page-desc">
            Barcodes and QR codes scanned on linked phones are saved here. In the Page Snap code scanner, turn on the <strong>“Barcode to {data.serverName}”</strong> pill at the bottom of the camera while a phone is linked.
          </p>
        </div>
        {codes.length > 0 ? (
          <div className="page-actions">
            <button type="button" className={'btn btn-outline' + (clearing ? ' is-loading' : '')} onClick={clearAll} disabled={clearing}>
              <span className="btn-spinner" />
              <Icon name="trash" />
              Clear all
            </button>
          </div>
        ) : null}
      </div>

      {codes.length === 0 ? (
        <div className="empty">
          <div className="empty-icon">
            <Icon name="barcode" />
          </div>
          <h2 className="empty-title">No codes yet</h2>
          <p className="empty-desc">Link a phone, open the code scanner in Page Snap and switch on the pill at the bottom of the camera. Every barcode or QR code you scan is saved here with the phone it came from.</p>
          <div className="empty-actions">
            <Link className="btn btn-outline" to="/phones">
              <Icon name="smartphone" />
              Manage phones
            </Link>
          </div>
        </div>
      ) : (
        <div className="tbl-wrap">
          <table className="tbl tbl-codes">
            <thead>
              <tr>
                <th>Code</th>
                <th>Format</th>
                <th>Phone</th>
                <th>Scanned</th>
                <th className="right">
                  <span className="sr-only">Actions</span>
                </th>
              </tr>
            </thead>
            <tbody>
              {codes.map((c) => (
                <tr key={c.id}>
                  <td className="td-main td-code">
                    <div className="code-text">{c.text}</div>
                  </td>
                  <td data-label="Format">
                    <span className="code-format">{c.format || 'CODE'}</span>
                  </td>
                  <td data-label="Phone">
                    {c.tag ? (
                      <span className="owner">
                        <Icon name="smartphone" />
                        <span>{c.tag}</span>
                      </span>
                    ) : (
                      <span className="hint">—</span>
                    )}
                  </td>
                  <td data-label="Scanned" className="nowrap">
                    <Time value={c.received_at} mode="relative" />
                  </td>
                  <td data-label="" className="td-actions">
                    <div className="actions">
                      <CopyButton value={c.text} label="Copy code" title="Copy" />
                      <button type="button" className="btn btn-ghost btn-icon btn-sm" onClick={() => setDialog({ type: 'delete', code: c })} aria-label="Delete code" title="Delete">
                        <Icon name="trash" />
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      <ConfirmDialog
        open={!!dialog && dialog.type === 'delete'}
        title="Delete code"
        desc="Remove this scanned code from the list? This cannot be undone."
        confirmLabel="Delete code"
        danger
        onClose={() => setDialog(null)}
        onConfirm={async () => {
          const res = await api('codes/' + dialog.code.id + '/delete', { method: 'POST' });
          toast.flash(res.flash);
          setDialog(null);
          await load();
        }}
      />
    </>
  );
}
