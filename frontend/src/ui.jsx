import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import ICONS from './icons.json';
import { asset } from './api';

// ---------------------------------------------------------------------------
// Icons & brand
// ---------------------------------------------------------------------------

export function Icon({ name, className = '' }) {
  const inner = ICONS[name] || ICONS.file;
  return (
    <svg
      className={'icon' + (className ? ' ' + className : '')}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="2"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
      focusable="false"
      dangerouslySetInnerHTML={{ __html: inner }}
    />
  );
}

export function BrandMark({ className = '' }) {
  return (
    <span className={'brand-mark' + (className ? ' ' + className : '')} aria-hidden="true">
      <img src={asset('logo-192.png')} alt="" />
    </span>
  );
}

export const CREDIT = 'Made with love by Bluedot Technology Ltd.';

export function Credit({ className = '' }) {
  return (
    <p className={'credit' + (className ? ' ' + className : '')}>
      Made with <Icon name="heart" className="heart" />
      <span className="sr-only">love</span> by <strong>Bluedot Technology Ltd.</strong>
    </p>
  );
}

// ---------------------------------------------------------------------------
// Formatting
// ---------------------------------------------------------------------------

export function humanDiff(seconds) {
  const future = seconds > 0;
  const s = Math.abs(seconds);
  const ago = (n, unit) => (future ? `in ${n} ${unit}${n === 1 ? '' : 's'}` : `${n} ${unit}${n === 1 ? '' : 's'} ago`);
  if (s < 45) return future ? 'in a few seconds' : 'just now';
  if (s < 90) return future ? 'in 1 minute' : '1 minute ago';
  if (s < 3600) return ago(Math.round(s / 60), 'minute');
  if (s < 5400) return future ? 'in 1 hour' : '1 hour ago';
  if (s < 86400) return ago(Math.round(s / 3600), 'hour');
  if (s < 129600) return future ? 'in 1 day' : '1 day ago';
  if (s < 2592000) return ago(Math.round(s / 86400), 'day');
  if (s < 3888000) return future ? 'in 1 month' : '1 month ago';
  if (s < 31536000) return ago(Math.round(s / 2592000), 'month');
  return ago(Math.max(1, Math.round(s / 31536000)), 'year');
}

export function parseUtc(utc) {
  if (utc == null) return new Date(NaN);
  const text = String(utc).trim();
  if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(text)) return new Date(text.replace(' ', 'T') + 'Z');
  return new Date(text);
}

export function relTime(utc) {
  const d = parseUtc(utc);
  if (isNaN(d.getTime())) return '';
  return humanDiff(Math.round((d.getTime() - Date.now()) / 1000));
}

export function absTime(utc) {
  const d = parseUtc(utc);
  if (isNaN(d.getTime())) return '';
  return d.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

export function fromUnix(seconds) {
  return new Date(Number(seconds) * 1000).toISOString().slice(0, 19).replace('T', ' ');
}

export function Time({ value, mode = 'relative', className = '' }) {
  const text = mode === 'relative' ? relTime(value) : absTime(value);
  const iso = parseUtc(value);
  return (
    <time className={className} dateTime={isNaN(iso.getTime()) ? undefined : iso.toISOString()} data-format={mode} title={absTime(value)}>
      {text}
    </time>
  );
}

export function fmtBytes(bytes) {
  const n = Number(bytes) || 0;
  if (n < 1024) return n + ' B';
  const units = ['KB', 'MB', 'GB', 'TB'];
  let value = n / 1024;
  let i = 0;
  while (value >= 1024 && i < units.length - 1) {
    value /= 1024;
    i++;
  }
  const decimals = value >= 100 ? 0 : value >= 10 ? 1 : 2;
  return value.toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) + ' ' + units[i];
}

export function plural(n, one, many) {
  return n === 1 ? one : many;
}

// ---------------------------------------------------------------------------
// Theme (light / dark / system) — same storage key as assets/theme.js
// ---------------------------------------------------------------------------

const THEME_KEY = 'pagesnap-theme';

export function storedTheme() {
  try {
    const v = localStorage.getItem(THEME_KEY);
    if (v === 'light' || v === 'dark' || v === 'system') return v;
  } catch (err) {}
  return 'system';
}

export function applyTheme(pref) {
  const mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  const dark = pref === 'dark' || (pref === 'system' && mq && mq.matches);
  document.documentElement.classList.toggle('dark', !!dark);
  document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
}

export function useTheme() {
  const [pref, setPref] = useState(storedTheme);
  useEffect(() => {
    applyTheme(pref);
    const mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    if (!mq || !mq.addEventListener) return undefined;
    const onChange = () => {
      if (storedTheme() === 'system') applyTheme('system');
    };
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, [pref]);
  const choose = useCallback((next) => {
    try {
      localStorage.setItem(THEME_KEY, next);
    } catch (err) {}
    setPref(next);
  }, []);
  return [pref, choose];
}

export function ThemeSwitch({ pref, onChange }) {
  const options = [
    ['light', 'sun', 'Light theme', 'Light'],
    ['dark', 'moon', 'Dark theme', 'Dark'],
    ['system', 'monitor', 'System theme', 'System'],
  ];
  return (
    <div className="theme-switch" role="group" aria-label="Theme">
      {options.map(([key, icon, label, title]) => (
        <button
          key={key}
          type="button"
          data-theme-set={key}
          className={pref === key ? 'is-active' : ''}
          aria-pressed={pref === key ? 'true' : 'false'}
          aria-label={label}
          title={title}
          onClick={() => onChange(key)}
        >
          <Icon name={icon} />
        </button>
      ))}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Toasts
// ---------------------------------------------------------------------------

const ToastCtx = createContext(() => {});

export function useToast() {
  return useContext(ToastCtx);
}

export function ToastProvider({ children }) {
  const [toasts, setToasts] = useState([]);
  const seq = useRef(0);

  const push = useCallback((message, kind = 'success') => {
    if (!message) return;
    const id = ++seq.current;
    setToasts((list) => [...list.slice(-3), { id, message, kind, leaving: false }]);
    window.setTimeout(() => {
      setToasts((list) => list.map((t) => (t.id === id ? { ...t, leaving: true } : t)));
      window.setTimeout(() => setToasts((list) => list.filter((t) => t.id !== id)), 220);
    }, 2800);
  }, []);

  const value = useMemo(() => {
    const fn = (message, kind) => push(message, kind);
    fn.flash = (flash) => {
      if (flash && flash.message) push(flash.message, flash.type === 'error' ? 'error' : flash.type === 'info' ? 'info' : 'success');
    };
    return fn;
  }, [push]);

  return (
    <ToastCtx.Provider value={value}>
      {children}
      <div className="toast-root" id="toast-root" aria-live="polite">
        {toasts.map((t) => (
          <div key={t.id} className={'toast' + (t.kind === 'error' ? ' is-error' : '') + (t.leaving ? ' is-leaving' : '')} role="status">
            <Icon name={t.kind === 'error' ? 'circle-alert' : 'circle-check'} />
            <span>{t.message}</span>
          </div>
        ))}
      </div>
    </ToastCtx.Provider>
  );
}

// ---------------------------------------------------------------------------
// Clipboard
// ---------------------------------------------------------------------------

export async function copyText(text) {
  if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
  const area = document.createElement('textarea');
  area.value = text;
  area.setAttribute('readonly', '');
  area.style.position = 'fixed';
  area.style.top = '0';
  area.style.left = '0';
  area.style.opacity = '0';
  document.body.appendChild(area);
  area.focus();
  area.select();
  try {
    const ok = document.execCommand('copy');
    document.body.removeChild(area);
    if (!ok) throw new Error('copy failed');
  } catch (err) {
    document.body.removeChild(area);
    throw err;
  }
  return undefined;
}

export function CopyButton({ value, className = 'btn btn-ghost btn-icon btn-sm', label = 'Copy', title = 'Copy', children }) {
  const toast = useToast();
  const onCopy = () => {
    if (!value) return;
    copyText(String(value)).then(
      () => toast('Copied to clipboard'),
      () => toast('Could not copy — select the text and copy it manually.', 'error')
    );
  };
  return (
    <button type="button" className={className} onClick={onCopy} aria-label={label} title={title}>
      {children || <Icon name="copy" />}
    </button>
  );
}

// ---------------------------------------------------------------------------
// Native <dialog> wrapper (focus trap, Esc and backdrop close come for free)
// ---------------------------------------------------------------------------

export function Dialog({ open, onClose, className = '', labelledBy, children }) {
  const ref = useRef(null);
  const closeRef = useRef(onClose);
  closeRef.current = onClose;

  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    if (open && !el.open) {
      if (typeof el.showModal === 'function') {
        try {
          el.showModal();
        } catch (err) {
          el.setAttribute('open', '');
        }
      } else {
        el.setAttribute('open', '');
      }
    } else if (!open && el.open) {
      el.close();
    }
  }, [open]);

  useEffect(() => {
    const el = ref.current;
    if (!el) return undefined;
    const onCancel = (e) => {
      e.preventDefault();
      closeRef.current();
    };
    const onClick = (e) => {
      if (e.target === el) closeRef.current();
    };
    el.addEventListener('cancel', onCancel);
    el.addEventListener('click', onClick);
    return () => {
      el.removeEventListener('cancel', onCancel);
      el.removeEventListener('click', onClick);
    };
  }, []);

  return (
    <dialog ref={ref} className={'dialog ' + className} aria-labelledby={labelledBy}>
      {open ? children : null}
    </dialog>
  );
}

/** Standard dialog header with title, description and close button. */
export function DialogHeader({ id, title, desc, onClose }) {
  return (
    <div className="dialog-header">
      <h2 className="dialog-title" id={id}>
        {title}
      </h2>
      {desc ? <p className="dialog-desc">{desc}</p> : null}
      <button type="button" className="dialog-close" onClick={onClose} aria-label="Close">
        <Icon name="x" />
      </button>
    </div>
  );
}

/** Primary/secondary submit button that shows the shared spinner while busy. */
export function SubmitButton({ busy, className = 'btn btn-primary', children, ...rest }) {
  return (
    <button type="submit" className={className + (busy ? ' is-loading' : '')} disabled={busy || rest.disabled} {...rest}>
      <span className="btn-spinner" />
      {children}
    </button>
  );
}

// ---------------------------------------------------------------------------
// Row action menu ("⋯")
// ---------------------------------------------------------------------------

export function Menu({ label, children }) {
  const [open, setOpen] = useState(false);
  const ref = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const onDown = (e) => {
      if (ref.current && !ref.current.contains(e.target)) setOpen(false);
    };
    const onKey = (e) => {
      if (e.key === 'Escape') setOpen(false);
    };
    document.addEventListener('mousedown', onDown);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onDown);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);
  const close = () => setOpen(false);
  return (
    <div className="menu" data-menu ref={ref}>
      <button
        type="button"
        className="btn btn-ghost btn-icon btn-sm"
        data-menu-trigger
        aria-haspopup="menu"
        aria-expanded={open ? 'true' : 'false'}
        aria-label={label}
        title="Actions"
        onClick={(e) => {
          e.stopPropagation();
          setOpen((v) => !v);
        }}
      >
        <Icon name="more-horizontal" />
      </button>
      <div className="menu-content" role="menu" hidden={!open}>
        {open ? children(close) : null}
      </div>
    </div>
  );
}
