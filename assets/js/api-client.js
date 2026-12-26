/**
 * ManasFresh plain-JS API client (Section 18).
 * - Base URL from window.MF_CONFIG
 * - JSON envelope unwrapping
 * - X-CSRF-Token injection
 * - 15s timeout
 * - Retry ONLY for GET or requests with an Idempotency-Key
 * - Redirect to login page on 401 when requested
 */
(function (global) {
  'use strict';

  const cfg = global.MF_CONFIG || { basePath: '', csrfToken: '' };

  function url(path) {
    const base = (cfg.basePath || '').replace(/\/+$/, '');
    const clean = String(path || '').replace(/^\/+/, '');
    return base + '/' + clean;
  }

  function makeIdempotencyKey(prefix) {
    const arr = new Uint8Array(12);
    (global.crypto || global.msCrypto).getRandomValues(arr);
    const hex = Array.from(arr, b => b.toString(16).padStart(2, '0')).join('');
    return (prefix || 'mf') + '-' + hex;
  }

  function formatInr(amountStr) {
    const n = Number(amountStr || 0);
    if (!Number.isFinite(n)) return '₹0.00';
    return '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function esc(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  async function request(path, options) {
    const opts = options || {};
    const method = (opts.method || 'GET').toUpperCase();
    const headers = Object.assign({ Accept: 'application/json' }, opts.headers || {});
    const isFormData = opts.body instanceof FormData;

    if (method !== 'GET' && method !== 'HEAD') {
      headers['X-CSRF-Token'] = cfg.csrfToken || '';
      if (!isFormData && opts.body !== undefined) {
        headers['Content-Type'] = 'application/json';
      }
    }

    if (opts.idempotencyKey) {
      headers['Idempotency-Key'] = opts.idempotencyKey;
    }

    const canRetry = method === 'GET' || Boolean(opts.idempotencyKey);
    const maxAttempts = canRetry ? 2 : 1;
    let lastError = null;

    for (let attempt = 1; attempt <= maxAttempts; attempt++) {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), opts.timeoutMs || 15000);
      try {
        const res = await fetch(url(path), {
          method,
          headers,
          credentials: 'same-origin',
          signal: controller.signal,
          body: isFormData ? opts.body : (opts.body !== undefined ? JSON.stringify(opts.body) : undefined),
        });
        clearTimeout(timer);

        let payload = null;
        try {
          payload = await res.json();
        } catch (e) {
          payload = { success: false, message: 'Unexpected server response.', data: null, error_code: 'BAD_RESPONSE' };
        }

        if (res.status === 401 && opts.redirectOn401 !== false) {
          const next = encodeURIComponent(location.pathname + location.search);
          location.href = url('login.php?next=' + next);
          throw new Error(payload.message || 'Please sign in.');
        }

        if (!res.ok || !payload.success) {
          const err = new Error(payload.message || 'Request failed.');
          err.status = res.status;
          err.code = payload.error_code || 'ERROR';
          err.errors = payload.errors || {};
          throw err;
        }

        if (payload.data && payload.data.csrf_token) {
          cfg.csrfToken = payload.data.csrf_token;
        }
        return payload.data;
      } catch (err) {
        clearTimeout(timer);
        lastError = err;
        if (err && err.status) {
          // HTTP errors (4xx/5xx except transient 502/503/504) are not retried
          if (attempt < maxAttempts && [502, 503, 504].includes(err.status)) {
            await new Promise(r => setTimeout(r, 400));
            continue;
          }
          throw err;
        }
        if (attempt < maxAttempts) {
          await new Promise(r => setTimeout(r, 400));
          continue;
        }
        throw err;
      }
    }
    throw lastError;
  }

  function showToast(message, type) {
    let wrap = document.getElementById('mf-toast-wrap');
    if (!wrap) {
      wrap = document.createElement('div');
      wrap.id = 'mf-toast-wrap';
      wrap.className = 'mf-toast-container';
      document.body.appendChild(wrap);
    }
    const cls = type === 'error' ? 'bg-danger text-white' : (type === 'warning' ? 'bg-warning text-dark' : 'bg-success text-white');
    const el = document.createElement('div');
    el.className = 'toast show align-items-center border-0 mb-2 ' + cls;
    el.setAttribute('role', 'alert');
    el.innerHTML = '<div class="d-flex"><div class="toast-body">' + esc(message) + '</div>'
      + '<button type="button" class="btn-close btn-close-white me-2 m-auto" aria-label="Close"></button></div>';
    el.querySelector('.btn-close').addEventListener('click', () => el.remove());
    wrap.appendChild(el);
    setTimeout(() => el.remove(), 4200);
  }

  function renderUpiQr(targetEl, upiLink) {
    if (!targetEl || !upiLink || typeof global.qrcode !== 'function') return;
    try {
      const qr = global.qrcode(0, 'M');
      qr.addData(upiLink);
      qr.make();
      targetEl.innerHTML = qr.createSvgTag({ scalable: true, margin: 2 });
    } catch (e) {
      targetEl.textContent = '';
    }
  }

  global.MFApi = {
    url,
    request,
    get: (p, o) => request(p, Object.assign({ method: 'GET' }, o)),
    post: (p, body, o) => request(p, Object.assign({ method: 'POST', body }, o)),
    patch: (p, body, o) => request(p, Object.assign({ method: 'PATCH', body }, o)),
    del: (p, o) => request(p, Object.assign({ method: 'DELETE' }, o)),
    makeIdempotencyKey,
    formatInr,
    esc,
    toast: showToast,
    renderUpiQr,
  };
})(window);
