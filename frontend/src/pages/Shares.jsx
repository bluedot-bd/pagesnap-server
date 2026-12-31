import React, { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../api';
import { useAuth, useTitle } from '../auth';
import { CopyButton, Icon, Time, useToast } from '../ui';
import { RevokeShareDialog } from '../dialogs';

export function SharesPage() {
  useTitle('Shares');
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const { refresh } = useAuth();
  const toast = useToast();
  const createdToken = params.get('created') || '';

  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [dialog, setDialog] = useState(null);
  const [clearing, setClearing] = useState(false);

  const load = useCallback(async () => {
    try {
      const res = await api('shares' + (createdToken ? '?created=' + encodeURIComponent(createdToken) : ''));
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
  }, [createdToken, refresh, navigate]);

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
            <button type="button" className="btn btn-outline btn-sm" onClick={load}>
              <Icon name="refresh" />
              Try again
            </button>
          </>
        ) : (
          <>
            <span className="spinner" aria-hidden="true" />
            Loading shares…
          </>
        )}
      </div>
    );
  }

  const shares = data.shares || [];
  const created = data.created;

  const clearInactive = async () => {
    if (clearing) return;
    setClearing(true);
    try {
      const res = await api('shares/clear', { method: 'POST' });
      toast.flash(res.flash);
      await load();
      refresh();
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
          <h1 className="page-title">Shares</h1>
          <p className="page-desc">Private links that expire on their own. Anyone with the link can download the file until it expires, reaches its download limit, or you revoke it.</p>
        </div>
        {data.hasInactive ? (
          <div className="page-actions">
            <button type="button" className={'btn btn-outline' + (clearing ? ' is-loading' : '')} onClick={clearInactive} disabled={clearing}>
              <span className="btn-spinner" />
              <Icon name="trash" />
              Clear inactive
            </button>
          </div>
        ) : null}
      </div>

      {created ? (
        <div className="alert alert-success">
          <Icon name="circle-check" />
          <div className="alert-body">
            <div className="alert-title">Share link created</div>
            <div className="alert-desc">
              Anyone with this link can download “{created.file_name}” <Time value={created.expires_at} mode="relative" />. Send it to whoever needs the file.
            </div>
            <div className="alert-link-row">
              <span className="link-chip">
                <span>{created.url}</span>
                <CopyButton value={created.url} className="link-chip-btn" label="Copy share link" title="Copy link" />
              </span>
              <a className="btn btn-outline btn-sm" href={created.url} target="_blank" rel="noopener">
                <Icon name="external-link" />
                Open link
              </a>
            </div>
          </div>
        </div>
      ) : null}

      {shares.length === 0 ? (
        <div className="empty">
          <div className="empty-icon">
            <Icon name="link" />
          </div>
          <h2 className="empty-title">No share links yet</h2>
          <p className="empty-desc">
            Open any file and choose <strong>Share</strong> to create a private link that expires on its own. Files stay private until you do.
          </p>
          <div className="empty-actions">
            <Link className="btn btn-primary" to="/files">
              <Icon name="folder" />
              Browse files
            </Link>
          </div>
        </div>
      ) : (
        <div className="tbl-wrap">
          <table className="tbl">
            <thead>
              <tr>
                <th>File</th>
                <th>Link</th>
                <th>Status</th>
                <th className="right">Downloads</th>
                <th>Expires</th>
                <th className="right">
                  <span className="sr-only">Actions</span>
                </th>
              </tr>
            </thead>
            <tbody>
              {shares.map((s) => (
                <tr key={s.id}>
                  <td className="td-main">
                    <div className="cell-file">
                      <span className="file-icon" data-kind={s.fileKind}>
                        <Icon name={s.fileIcon} />
                      </span>
                      <div className="cell-file-text">
                        <Link className="cell-file-name" to={'/files/' + s.file_id} title={s.file_name}>
                          {s.file_name}
                        </Link>
                        <span className="cell-sub">
                          {(s.file_folder === '' ? 'Files' : s.file_folder) + (s.note ? ' · ' + s.note : '')}
                        </span>
                      </div>
                    </div>
                  </td>
                  <td data-label="Link">
                    <span className="link-chip">
                      <span>{s.url}</span>
                      <CopyButton value={s.url} className="link-chip-btn" label="Copy share link" title="Copy link" />
                    </span>
                  </td>
                  <td data-label="Status">
                    <span className={'badge ' + s.badgeClass}>{s.badgeLabel}</span>
                  </td>
                  <td data-label="Downloads" className="right nowrap">
                    {s.download_count}
                    {s.max_downloads !== null ? ' / ' + s.max_downloads : ''}
                  </td>
                  <td data-label="Expires" className="nowrap">
                    <Time value={s.expires_at} mode="relative" />
                  </td>
                  <td data-label="" className="td-actions">
                    {s.state === 'active' ? (
                      <div className="actions">
                        <a className="btn btn-ghost btn-icon btn-sm" href={s.url} target="_blank" rel="noopener" aria-label="Open share link" title="Open link">
                          <Icon name="external-link" />
                        </a>
                        <button type="button" className="btn btn-ghost btn-icon btn-sm" onClick={() => setDialog({ type: 'revoke', share: s })} aria-label="Revoke share link" title="Revoke">
                          <Icon name="ban" />
                        </button>
                      </div>
                    ) : null}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      <RevokeShareDialog
        share={dialog && dialog.type === 'revoke' ? dialog.share : null}
        onClose={() => setDialog(null)}
        onDone={() => {
          setDialog(null);
          load();
          refresh();
        }}
      />
    </>
  );
}
