import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useOutletContext, useParams, useSearchParams } from 'react-router-dom';
import { api, appUrl, getCsrf } from '../api';
import { useAuth, useTitle } from '../auth';
import { CopyButton, Dialog, DialogHeader, Icon, Menu, SubmitButton, Time, plural, useToast } from '../ui';
import { ConfirmDialog, DeleteFileDialog, FormError, MoveFileDialog, RenameFileDialog, RevokeShareDialog, ShareDialog } from '../dialogs';

export function filesLink({ folder = '', q = '', phone = 0, page = 1 } = {}) {
  const p = new URLSearchParams();
  if (q === '' && folder) p.set('folder', folder);
  if (q) p.set('q', q);
  if (phone) p.set('phone', String(phone));
  if (page > 1) p.set('page', String(page));
  const s = p.toString();
  return '/files' + (s ? '?' + s : '');
}

// ---------------------------------------------------------------------------
// Files & folders list
// ---------------------------------------------------------------------------

function NewFolderDialog({ open, folderName, folder, onClose, onDone }) {
  const toast = useToast();
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => {
    if (open) {
      setName('');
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
      const res = await api('folders/create', { method: 'POST', body: { folder, name } });
      toast.flash(res.flash);
      onDone();
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };
  return (
    <Dialog open={open} onClose={onClose} className="dialog-sm" labelledBy="new-folder-title">
      {open ? (
        <>
          <DialogHeader id="new-folder-title" title="New folder" desc={'Create a folder inside “' + folderName + '”.'} onClose={onClose} />
          <form className="dialog-form" onSubmit={submit}>
            <div className="dialog-body">
              <FormError error={error} />
              <div className="field">
                <label className="label" htmlFor="new-folder-name">
                  Folder name
                </label>
                <input className="input" id="new-folder-name" maxLength="80" required placeholder="e.g. Invoices" autoComplete="off" value={name} onChange={(e) => setName(e.target.value)} autoFocus />
              </div>
            </div>
            <div className="dialog-footer">
              <button type="button" className="btn btn-outline" onClick={onClose} disabled={busy}>
                Cancel
              </button>
              <SubmitButton busy={busy}>Create folder</SubmitButton>
            </div>
          </form>
        </>
      ) : null}
    </Dialog>
  );
}

export function FilesPage() {
  useTitle('Files');
  const [params, setParams] = useSearchParams();
  const navigate = useNavigate();
  const toast = useToast();
  const { refresh } = useAuth();
  const outlet = useOutletContext() || {};

  const folder = params.get('folder') || '';
  const q = params.get('q') || '';
  const phoneId = Math.max(0, parseInt(params.get('phone') || '0', 10) || 0);
  const page = Math.max(1, parseInt(params.get('page') || '1', 10) || 1);

  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [search, setSearch] = useState(q);
  const [dragging, setDragging] = useState(false);
  const [upload, setUpload] = useState(null);
  const [dialog, setDialog] = useState(null);
  const fileInput = useRef(null);
  const dragDepth = useRef(0);

  useEffect(() => {
    setSearch(q);
  }, [q]);

  const load = useCallback(async () => {
    try {
      const qs = new URLSearchParams();
      if (folder && !q) qs.set('folder', folder);
      if (q) qs.set('q', q);
      if (phoneId) qs.set('phone', String(phoneId));
      if (page > 1) qs.set('page', String(page));
      const s = qs.toString();
      const res = await api('files' + (s ? '?' + s : ''));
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
  }, [folder, q, phoneId, page, refresh, navigate]);

  useEffect(() => {
    load();
  }, [load]);

  // Search as you type: update the URL (history replace) after a short pause.
  useEffect(() => {
    if (search === q) return undefined;
    const timer = window.setTimeout(() => {
      const next = new URLSearchParams(params);
      const value = search.trim();
      if (value) {
        next.set('q', value);
        next.delete('folder');
      } else {
        next.delete('q');
      }
      next.delete('page');
      setParams(next, { replace: true });
    }, 300);
    return () => window.clearTimeout(timer);
  }, [search, q, params, setParams]);

  const applySearchNow = (value) => {
    const next = new URLSearchParams(params);
    const v = value.trim();
    if (v) {
      next.set('q', v);
      next.delete('folder');
    } else {
      next.delete('q');
    }
    next.delete('page');
    setParams(next, { replace: true });
  };

  const uploadFiles = (fileList) => {
    const files = Array.from(fileList || []);
    if (files.length === 0) return;
    const form = new FormData();
    form.append('folder', q ? '' : folder);
    files.forEach((f) => form.append('files[]', f, f.name));
    setUpload({ label: 'Uploading ' + files.length + ' ' + plural(files.length, 'file', 'files') + '…', pct: 0 });

    const xhr = new XMLHttpRequest();
    xhr.open('POST', appUrl('/api/admin/files/upload'), true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.setRequestHeader('X-CSRF-Token', getCsrf());
    xhr.upload.addEventListener('progress', (e) => {
      if (!e.lengthComputable) return;
      const pct = Math.round((e.loaded / e.total) * 100);
      setUpload((u) => (u ? { ...u, pct } : u));
    });
    xhr.addEventListener('load', () => {
      setUpload(null);
      let res = null;
      try {
        res = JSON.parse(xhr.responseText);
      } catch (err) {
        res = null;
      }
      if (xhr.status >= 200 && xhr.status < 400 && res && res.ok) {
        (res.messages || []).forEach((m) => toast.flash(m));
        load();
        refresh();
        return;
      }
      if (xhr.status === 401) {
        refresh().then(() => navigate('/login', { replace: true }));
        return;
      }
      toast((res && res.error) || 'Upload failed (HTTP ' + xhr.status + '). Check the file size and try again.', 'error');
    });
    xhr.addEventListener('error', () => {
      setUpload(null);
      toast('Upload failed. Is the server still running?', 'error');
    });
    xhr.send(form);
  };
  const uploadRef = useRef(uploadFiles);
  uploadRef.current = uploadFiles;

  useEffect(() => {
    const hasFiles = (e) => e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1;
    const onEnter = (e) => {
      if (!hasFiles(e)) return;
      e.preventDefault();
      dragDepth.current += 1;
      setDragging(true);
    };
    const onOver = (e) => {
      if (!hasFiles(e)) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'copy';
    };
    const onLeave = (e) => {
      if (!hasFiles(e)) return;
      dragDepth.current = Math.max(0, dragDepth.current - 1);
      if (dragDepth.current === 0) setDragging(false);
    };
    const onDrop = (e) => {
      if (!hasFiles(e)) return;
      e.preventDefault();
      dragDepth.current = 0;
      setDragging(false);
      if (e.dataTransfer.files && e.dataTransfer.files.length > 0) uploadRef.current(e.dataTransfer.files);
    };
    window.addEventListener('dragenter', onEnter);
    window.addEventListener('dragover', onOver);
    window.addEventListener('dragleave', onLeave);
    window.addEventListener('drop', onDrop);
    return () => {
      window.removeEventListener('dragenter', onEnter);
      window.removeEventListener('dragover', onOver);
      window.removeEventListener('dragleave', onLeave);
      window.removeEventListener('drop', onDrop);
    };
  }, []);

  const afterChange = () => {
    setDialog(null);
    load();
    refresh();
    if (outlet && outlet.refreshSession) outlet.refreshSession();
  };

  if (!data && !error) {
    return (
      <div className="boot-screen">
        <span className="spinner" aria-hidden="true" />
        Loading files…
      </div>
    );
  }
  if (!data) {
    return (
      <div className="empty">
        <div className="empty-icon">
          <Icon name="alert-triangle" />
        </div>
        <h2 className="empty-title">Could not load files</h2>
        <p className="empty-desc">{error}</p>
        <div className="empty-actions">
          <button type="button" className="btn btn-outline" onClick={load}>
            <Icon name="refresh" />
            Try again
          </button>
        </div>
      </div>
    );
  }

  const isSearching = q !== '' || (phoneId > 0 && data.phone !== null);
  const currentLabel = folder === '' ? 'All files' : folder.split('/').pop();
  const crumbs = data.crumbs || [];
  const folders = data.folders || [];
  const files = data.files || [];
  const pages = data.pages || 1;

  return (
    <>
      <div className="page-head">
        <div className="page-head-text">
          <h1 className="page-title">Files</h1>
          <p className="page-desc">Everything uploaded here and sent from your linked phones. Files stay private until you create an expiring share link.</p>
        </div>
        <div className="page-actions">
          <button type="button" className="btn btn-outline" onClick={() => setDialog({ type: 'new-folder' })}>
            <Icon name="folder-plus" />
            New folder
          </button>
          <button type="button" className="btn btn-primary" onClick={() => fileInput.current && fileInput.current.click()}>
            <Icon name="upload" />
            Upload
          </button>
        </div>
      </div>

      <input
        ref={fileInput}
        type="file"
        id="file-input"
        multiple
        aria-label="Choose files to upload"
        style={{ display: 'none' }}
        onChange={(e) => {
          if (e.target.files && e.target.files.length > 0) uploadFiles(e.target.files);
          e.target.value = '';
        }}
      />

      <div className="toolbar">
        <div className="crumbs-group">
          <nav className="crumbs" aria-label="Breadcrumb">
            <Link to="/files" title="Top level">
              <Icon name="folder" className="home-icon" />
              <span className="sr-only">Top level</span>
            </Link>
            {isSearching ? (
              <>
                {phoneId > 0 && data.phone ? (
                  <>
                    <span className="sep">
                      <Icon name="chevron-right" />
                    </span>
                    <span className="current">Uploads from {data.phone.tag}</span>
                  </>
                ) : null}
                {q ? (
                  <>
                    <span className="sep">
                      <Icon name="chevron-right" />
                    </span>
                    <span className="current">Search results</span>
                  </>
                ) : null}
              </>
            ) : crumbs.length === 0 ? (
              <>
                <span className="sep">
                  <Icon name="chevron-right" />
                </span>
                <span className="current">All files</span>
              </>
            ) : (
              crumbs.map((crumb, i) => {
                const last = i === crumbs.length - 1;
                return (
                  <React.Fragment key={crumb.path}>
                    <span className="sep">
                      <Icon name="chevron-right" />
                    </span>
                    {last ? (
                      <span className="current">{crumb.name}</span>
                    ) : (
                      <Link to={filesLink({ folder: crumb.path })}>{crumb.name}</Link>
                    )}
                  </React.Fragment>
                );
              })
            )}
          </nav>
          {phoneId > 0 && data.phone ? (
            <span className="filter-chip">
              <Icon name="smartphone" />
              From {data.phone.tag}
              <Link to={filesLink({ q })} aria-label="Remove phone filter">
                <Icon name="x" />
              </Link>
            </span>
          ) : null}
        </div>

        <form className="search" role="search" onSubmit={(e) => e.preventDefault()}>
          <Icon name="search" />
          <label className="sr-only" htmlFor="file-search">
            Search files
          </label>
          <input className="input" type="search" id="file-search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search files or phone tags…" autoComplete="off" />
          {q ? (
            <button
              type="button"
              className="search-clear"
              aria-label="Clear search"
              onClick={() => {
                setSearch('');
                applySearchNow('');
              }}
            >
              <Icon name="x" />
            </button>
          ) : null}
        </form>
      </div>

      {data.libraryIsEmpty && !isSearching ? (
        <div className="empty">
          <div className="empty-icon">
            <Icon name="inbox" />
          </div>
          <h2 className="empty-title">No files yet</h2>
          <p className="empty-desc">Upload something from this computer, or link the Page Snap phone app and let new scans arrive here automatically.</p>
          <div className="empty-actions">
            <button type="button" className="btn btn-primary" onClick={() => fileInput.current && fileInput.current.click()}>
              <Icon name="upload" />
              Upload files
            </button>
            <Link className="btn btn-outline" to="/phones">
              <Icon name="smartphone" />
              Link a phone
            </Link>
          </div>
        </div>
      ) : folders.length === 0 && files.length === 0 ? (
        <div className="empty">
          <div className="empty-icon">
            <Icon name={isSearching ? 'search' : 'folder'} />
          </div>
          {q ? (
            <>
              <h2 className="empty-title">No files match “{q}”</h2>
              <p className="empty-desc">Try a different file name or phone tag. Search looks at the whole library.</p>
              <div className="empty-actions">
                <Link className="btn btn-outline" to={filesLink({ phone: phoneId })}>
                  <Icon name="x" />
                  Clear search
                </Link>
              </div>
            </>
          ) : data.phone ? (
            <>
              <h2 className="empty-title">No files from “{data.phone.tag}” yet</h2>
              <p className="empty-desc">Scans sent from this phone will show up here. Check that the phone has linked successfully.</p>
              <div className="empty-actions">
                <Link className="btn btn-outline" to="/files">
                  <Icon name="arrow-left" />
                  All files
                </Link>
                <Link className="btn btn-outline" to="/phones">
                  <Icon name="smartphone" />
                  Phones
                </Link>
              </div>
            </>
          ) : (
            <>
              <h2 className="empty-title">This folder is empty</h2>
              <p className="empty-desc">Upload files with the button above, or drag and drop them anywhere on this page.</p>
              <div className="empty-actions">
                <button type="button" className="btn btn-primary" onClick={() => fileInput.current && fileInput.current.click()}>
                  <Icon name="upload" />
                  Upload files
                </button>
              </div>
            </>
          )}
        </div>
      ) : (
        <div className="file-list">
          <div className="file-row file-row-head" aria-hidden="true">
            <div>Name</div>
            <div>Uploaded by</div>
            <div>Size</div>
            <div>Added</div>
            <div></div>
          </div>

          {folders.map((f) => (
            <div className="file-row" key={'d:' + f.path}>
              <div className="file-cell-name">
                <span className="file-icon" data-kind="folder">
                  <Icon name="folder" />
                </span>
                <div className="file-name-wrap">
                  <Link className="file-title" to={filesLink({ folder: f.path })}>
                    {f.name}
                  </Link>
                  <span className="file-sub is-shown">
                    {f.count} {plural(f.count, 'file', 'files')}
                  </span>
                </div>
              </div>
              <div className="col-owner" />
              <div className="col-size" />
              <div className="col-date" />
              <div className="row-actions">
                <Menu label={'Actions for folder ' + f.name}>
                  {(close) => (
                    <>
                      <Link className="menu-item" to={filesLink({ folder: f.path })} role="menuitem" onClick={close}>
                        <Icon name="folder" />
                        Open folder
                      </Link>
                      <div className="menu-sep" />
                      <button
                        type="button"
                        className="menu-item menu-item-danger"
                        role="menuitem"
                        onClick={() => {
                          close();
                          setDialog({ type: 'delete-folder', folder: f });
                        }}
                      >
                        <Icon name="trash" />
                        Delete folder
                      </button>
                    </>
                  )}
                </Menu>
              </div>
            </div>
          ))}

          {files.map((file) => {
            const filePath = '/files/' + file.id;
            const downloadUrl = appUrl(filePath + '/download');
            return (
              <div className="file-row" key={'f:' + file.id}>
                <div className="file-cell-name">
                  <span className="file-icon" data-kind={file.kind}>
                    <Icon name={file.icon} />
                  </span>
                  <div className="file-name-wrap">
                    <Link className="file-title" to={filePath} title={file.name}>
                      {file.name}
                    </Link>
                    <span className="file-sub">
                      {file.kindLabel} · {file.sizeLabel} · {file.tag || 'Web upload'}
                    </span>
                  </div>
                </div>
                <div className="col-owner">
                  {file.tag ? (
                    <span className="owner" title={'Uploaded from phone “' + file.tag + '”'}>
                      <Icon name="smartphone" />
                      <span>{file.tag}</span>
                    </span>
                  ) : (
                    <span className="owner">Web</span>
                  )}
                </div>
                <div className="col-size">{file.sizeLabel}</div>
                <div className="col-date">
                  <Time value={file.created_at} mode="relative" />
                </div>
                <div className="row-actions">
                  <button type="button" className="btn btn-ghost btn-icon btn-sm" onClick={() => setDialog({ type: 'share', file })} aria-label={'Create share link for ' + file.name} title="Share">
                    <Icon name="link" />
                  </button>
                  <a className="btn btn-ghost btn-icon btn-sm" href={downloadUrl} aria-label={'Download ' + file.name} title="Download">
                    <Icon name="download" />
                  </a>
                  <Menu label={'More actions for ' + file.name}>
                    {(close) => (
                      <>
                        <Link className="menu-item" to={filePath} role="menuitem" onClick={close}>
                          <Icon name="eye" />
                          Details &amp; preview
                        </Link>
                        <button
                          type="button"
                          className="menu-item"
                          role="menuitem"
                          onClick={() => {
                            close();
                            setDialog({ type: 'rename', file });
                          }}
                        >
                          <Icon name="pencil" />
                          Rename
                        </button>
                        <button
                          type="button"
                          className="menu-item"
                          role="menuitem"
                          onClick={() => {
                            close();
                            setDialog({ type: 'move', file });
                          }}
                        >
                          <Icon name="folder" />
                          Move to…
                        </button>
                        <div className="menu-sep" />
                        <button
                          type="button"
                          className="menu-item menu-item-danger"
                          role="menuitem"
                          onClick={() => {
                            close();
                            setDialog({ type: 'delete', file });
                          }}
                        >
                          <Icon name="trash" />
                          Delete
                        </button>
                      </>
                    )}
                  </Menu>
                </div>
              </div>
            );
          })}
        </div>
      )}

      {pages > 1 ? (
        <div className="pagination">
          <span className="pagination-info">
            Showing {(data.page - 1) * data.perPage + 1}–{Math.min(data.total, data.page * data.perPage)} of {data.total}
          </span>
          <div className="pagination-actions">
            {data.page > 1 ? (
              <Link className="btn btn-outline btn-sm" to={filesLink({ folder, q, phone: phoneId, page: data.page - 1 })}>
                <Icon name="arrow-left" />
                Previous
              </Link>
            ) : (
              <span className="btn btn-outline btn-sm" aria-disabled="true">
                <Icon name="arrow-left" />
                Previous
              </span>
            )}
            <span className="pagination-info">
              Page {data.page} of {pages}
            </span>
            {data.page < pages ? (
              <Link className="btn btn-outline btn-sm" to={filesLink({ folder, q, phone: phoneId, page: data.page + 1 })}>
                Next
                <Icon name="chevron-right" />
              </Link>
            ) : (
              <span className="btn btn-outline btn-sm" aria-disabled="true">
                Next
                <Icon name="chevron-right" />
              </span>
            )}
          </div>
        </div>
      ) : null}

      {dragging ? (
        <div className="drop-overlay is-visible" aria-hidden="true" style={{ display: 'flex' }}>
          <div className="drop-box">
            <Icon name="upload" />
            <span className="drop-box-title">Drop files to upload</span>
            <span className="drop-box-desc">They will be added to the folder you are viewing.</span>
          </div>
        </div>
      ) : null}

      {upload ? (
        <div className="upload-panel is-active" id="upload-panel" role="status" aria-live="polite">
          <div className="upload-panel-head">
            <Icon name="upload" />
            <span id="upload-panel-label">{upload.label}</span>
            <span className="pct" id="upload-panel-pct">
              {upload.pct}%
            </span>
          </div>
          <div className="progress">
            <div className="progress-bar" id="upload-panel-bar" style={{ width: upload.pct + '%' }} />
          </div>
        </div>
      ) : null}

      <NewFolderDialog open={dialog && dialog.type === 'new-folder'} folder={q ? '' : folder} folderName={currentLabel} onClose={() => setDialog(null)} onDone={afterChange} />

      <ConfirmDialog
        open={!!dialog && dialog.type === 'delete-folder'}
        title="Delete folder"
        desc={
          dialog && dialog.folder ? (
            <>
              Delete the empty folder “<strong>{dialog.folder.name}</strong>”? Folders that still contain files or subfolders cannot be deleted.
            </>
          ) : (
            ''
          )
        }
        confirmLabel="Delete folder"
        danger
        onClose={() => setDialog(null)}
        onConfirm={async () => {
          const res = await api('folders/delete', { method: 'POST', body: { path: dialog.folder.path } });
          toast.flash(res.flash);
          afterChange();
        }}
      />

      <ShareDialog
        file={dialog && dialog.type === 'share' ? dialog.file : null}
        onClose={() => setDialog(null)}
        onCreated={(share) => {
          setDialog(null);
          navigate('/shares?created=' + encodeURIComponent(share.token));
        }}
      />
      <RenameFileDialog file={dialog && dialog.type === 'rename' ? dialog.file : null} onClose={() => setDialog(null)} onDone={afterChange} />
      <MoveFileDialog file={dialog && dialog.type === 'move' ? dialog.file : null} folders={data.allFolders || []} onClose={() => setDialog(null)} onDone={afterChange} />
      <DeleteFileDialog file={dialog && dialog.type === 'delete' ? dialog.file : null} onClose={() => setDialog(null)} onDone={afterChange} />
    </>
  );
}

// ---------------------------------------------------------------------------
// File details: preview, metadata, OCR text, share links
// ---------------------------------------------------------------------------

export function FilePage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const toast = useToast();
  const { refresh } = useAuth();
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [dialog, setDialog] = useState(null);
  useTitle(data ? data.file.name : 'File');

  const load = useCallback(async () => {
    try {
      const res = await api('files/' + encodeURIComponent(id));
      setData(res);
      setError(null);
    } catch (err) {
      if (err.status === 401) {
        await refresh();
        navigate('/login', { replace: true });
        return;
      }
      setData(null);
      setError({ title: err.status === 404 ? 'File not found' : 'Could not load the file', message: err.message });
    }
  }, [id, refresh, navigate]);

  useEffect(() => {
    load();
  }, [load]);

  if (error) {
    return (
      <>
        <Link className="back-link" to="/files">
          <Icon name="arrow-left" />
          <span>Back to Files</span>
        </Link>
        <div className="empty">
          <div className="empty-icon">
            <Icon name="alert-triangle" />
          </div>
          <h2 className="empty-title">{error.title}</h2>
          <p className="empty-desc">{error.message}</p>
          <div className="empty-actions">
            <Link className="btn btn-outline" to="/files">
              <Icon name="arrow-left" />
              All files
            </Link>
          </div>
        </div>
      </>
    );
  }
  if (!data) {
    return (
      <div className="boot-screen">
        <span className="spinner" aria-hidden="true" />
        Loading file…
      </div>
    );
  }

  const file = data.file;
  const folder = file.folder || '';
  const folderLink = filesLink({ folder });
  const fileBase = '/files/' + file.id;
  const viewUrl = appUrl(fileBase + '/view');
  const downloadUrl = appUrl(fileBase + '/download');
  const ocrDownloadUrl = appUrl(fileBase + '/ocr');
  const preview = data.preview;
  const shares = data.shares || [];

  const openShareDialog = () => setDialog({ type: 'share', file: { id: file.id, name: file.name } });
  const reload = (res) => {
    setDialog(null);
    if (res && res.flash) toast.flash(res.flash);
    load();
    refresh();
  };

  return (
    <>
      <Link className="back-link" to={folderLink}>
        <Icon name="arrow-left" />
        <span>Back to {folder === '' ? 'Files' : folder.split('/').pop()}</span>
      </Link>

      <div className="page-head">
        <div className="page-head-text file-heading">
          <span className="file-icon" data-kind={file.kind}>
            <Icon name={file.icon} />
          </span>
          <div className="file-heading-text">
            <h1 className="page-title break">{file.name}</h1>
            <p className="page-desc">
              {file.kindLabel} · {file.sizeLabel} · Added <Time value={file.created_at} mode="relative" />
            </p>
          </div>
        </div>
        <div className="page-actions">
          <button type="button" className="btn btn-outline" onClick={openShareDialog}>
            <Icon name="link" />
            Share
          </button>
          <a className="btn btn-primary" href={downloadUrl}>
            <Icon name="download" />
            Download
          </a>
        </div>
      </div>

      <div className="file-layout">
        <section className="card" aria-label="Preview">
          <div className={'preview preview-' + preview + (preview === 'audio' || preview === 'video' ? ' preview-media' : '')}>
            {preview === 'image' ? <img src={viewUrl} alt={'Preview of ' + file.name} /> : null}
            {preview === 'pdf' ? <iframe className="preview-frame" src={viewUrl} title={'Preview of ' + file.name} /> : null}
            {preview === 'text' ? <pre className="preview-text">{data.textPreview !== '' ? data.textPreview : 'This file is empty.'}</pre> : null}
            {preview === 'audio' ? <audio controls preload="metadata" src={viewUrl} /> : null}
            {preview === 'video' ? <video controls preload="metadata" src={viewUrl} /> : null}
            {preview === 'none' ? (
              <div className="preview-none">
                <span className="file-icon" data-kind={file.kind}>
                  <Icon name={file.icon} />
                </span>
                <span className="preview-none-title">No preview for this file type</span>
                <span className="preview-none-desc">Download the file to open it on your device.</span>
                <a className="btn btn-outline btn-sm" href={downloadUrl}>
                  <Icon name="download" />
                  Download
                </a>
              </div>
            ) : null}
          </div>
        </section>

        <div className="file-layout-side">
          <section className="card">
            <div className="card-header">
              <h2 className="card-title">Details</h2>
            </div>
            <div className="card-content">
              <dl className="meta-list">
                <dt>Folder</dt>
                <dd>
                  <Link to={folderLink}>{folder === '' ? 'Files' : folder}</Link>
                </dd>
                <dt>Size</dt>
                <dd>{file.sizeLabel}</dd>
                <dt>Type</dt>
                <dd>
                  {file.kindLabel}
                  {file.ext !== '' ? ' (.' + file.ext + ')' : ''}
                </dd>
                <dt>Added</dt>
                <dd>
                  <Time value={file.created_at} mode="absolute" />
                </dd>
                <dt>Uploaded by</dt>
                <dd>
                  {file.tag ? (
                    <span className="owner">
                      <Icon name="smartphone" />
                      <span>{file.tag}</span>
                    </span>
                  ) : (
                    <span className="owner">Web upload</span>
                  )}
                </dd>
                <dt>Source</dt>
                <dd>{file.source === 'phone' ? 'Page Snap phone app' : 'Browser upload'}</dd>
                {file.sha256 ? (
                  <>
                    <dt>SHA-256</dt>
                    <dd className="mono break" title={file.sha256}>
                      {file.sha256.slice(0, 16)}…
                    </dd>
                  </>
                ) : null}
              </dl>
              <div className="detail-actions">
                <button type="button" className="btn btn-outline btn-sm" onClick={() => setDialog({ type: 'rename', file })}>
                  <Icon name="pencil" />
                  Rename
                </button>
                <button type="button" className="btn btn-outline btn-sm" onClick={() => setDialog({ type: 'move', file })}>
                  <Icon name="folder" />
                  Move
                </button>
                <span className="spacer" />
                <button type="button" className="btn btn-destructive-outline btn-sm" onClick={() => setDialog({ type: 'delete', file })}>
                  <Icon name="trash" />
                  Delete
                </button>
              </div>
            </div>
          </section>

          <section className="card">
            <div className="card-header card-header-row">
              <div>
                <h2 className="card-title">Share links</h2>
                <p className="card-description">Private links that expire on their own.</p>
              </div>
              <button type="button" className="btn btn-primary btn-sm" onClick={openShareDialog}>
                <Icon name="plus" />
                New link
              </button>
            </div>
            <div className="card-content">
              {shares.length === 0 ? (
                <p className="hint">No share links yet. Create one to send this file to someone without giving them access to the server.</p>
              ) : (
                <div className="share-list">
                  {shares.map((s) => (
                    <div className="share-item" key={s.id}>
                      <div className="share-item-main">
                        <div>
                          <span className={'badge ' + s.badgeClass}>{s.badgeLabel}</span>
                        </div>
                        <span className="share-item-meta">
                          {s.state === 'active' ? (
                            <>
                              Expires <Time value={s.expires_at} mode="relative" />
                            </>
                          ) : s.state === 'expired' ? (
                            <>
                              Expired <Time value={s.expires_at} mode="relative" />
                            </>
                          ) : s.state === 'revoked' ? (
                            <>
                              Revoked <Time value={s.revoked_at} mode="relative" />
                            </>
                          ) : (
                            <>Download limit of {s.max_downloads} reached</>
                          )}{' '}
                          · {s.download_count} {plural(s.download_count, 'download', 'downloads')}
                          {s.note ? ' · ' + s.note : ''}
                        </span>
                      </div>
                      <div className="share-item-actions">
                        {s.state === 'active' ? (
                          <>
                            <a className="btn btn-ghost btn-icon btn-sm" href={s.url} target="_blank" rel="noopener" aria-label="Open share link" title="Open link">
                              <Icon name="external-link" />
                            </a>
                            <CopyButton value={s.url} label="Copy share link" title="Copy link" />
                            <button type="button" className="btn btn-ghost btn-icon btn-sm" onClick={() => setDialog({ type: 'revoke', share: s })} aria-label="Revoke share link" title="Revoke">
                              <Icon name="ban" />
                            </button>
                          </>
                        ) : null}
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </div>
          </section>

          {file.ocr_text.trim() !== '' ? (
            <section className="card">
              <div className="card-header card-header-row">
                <div>
                  <h2 className="card-title">OCR text</h2>
                  <p className="card-description">Extracted on the phone and sent along with the scan.</p>
                </div>
                <div className="page-actions">
                  <CopyButton value={file.ocr_text.trim()} className="btn btn-outline btn-sm" label="Copy OCR text" title="Copy">
                    <Icon name="copy" />
                    Copy
                  </CopyButton>
                  <a className="btn btn-outline btn-sm" href={ocrDownloadUrl}>
                    <Icon name="download" />
                    .txt
                  </a>
                </div>
              </div>
              <div className="card-content">
                <pre className="ocr-pre" id="ocr-text">
                  {file.ocr_text.trim()}
                </pre>
              </div>
            </section>
          ) : null}
        </div>
      </div>

      <ShareDialog
        file={dialog && dialog.type === 'share' ? dialog.file : null}
        onClose={() => setDialog(null)}
        onCreated={(share) => {
          setDialog(null);
          navigate('/shares?created=' + encodeURIComponent(share.token));
        }}
      />
      <RenameFileDialog file={dialog && dialog.type === 'rename' ? dialog.file : null} onClose={() => setDialog(null)} onDone={reload} />
      <MoveFileDialog file={dialog && dialog.type === 'move' ? dialog.file : null} folders={data.allFolders || []} onClose={() => setDialog(null)} onDone={reload} />
      <DeleteFileDialog
        file={dialog && dialog.type === 'delete' ? dialog.file : null}
        onClose={() => setDialog(null)}
        onDone={(res) => {
          setDialog(null);
          navigate(filesLink({ folder: res.folder || '' }));
          refresh();
        }}
      />
      <RevokeShareDialog share={dialog && dialog.type === 'revoke' ? dialog.share : null} onClose={() => setDialog(null)} onDone={reload} />
    </>
  );
}
