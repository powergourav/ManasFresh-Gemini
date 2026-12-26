/**
 * ManasFresh Storefront Interactions (plain JS, no build step).
 * Handles cart badge sync, guest Add-to-Cart sessionStorage handoff, and product pincode check.
 */
(function () {
  'use strict';

  const PENDING_KEY = 'mf_pending_cart_item';

  async function refreshCartBadge() {
    const badges = document.querySelectorAll('[data-cart-count]');
    if (!badges.length || !window.MF_CONFIG || !window.MF_CONFIG.loggedIn) return;
    try {
      const data = await MFApi.get('api/cart/index.php', { redirectOn401: false });
      badges.forEach(el => {
        el.textContent = String(data.total_quantity || 0);
        el.style.display = (data.total_quantity || 0) > 0 ? 'inline-flex' : 'none';
      });
    } catch (e) { /* silent */ }
  }

  // Re-attach any pending guest cart item after login redirect
  async function flushPendingCartItem() {
    if (!window.MF_CONFIG || !window.MF_CONFIG.loggedIn) return;
    const raw = sessionStorage.getItem(PENDING_KEY);
    if (!raw) return;
    sessionStorage.removeItem(PENDING_KEY);
    try {
      const item = JSON.parse(raw);
      if (item && item.product_id) {
        await MFApi.post('api/cart/add.php', { product_id: Number(item.product_id), quantity: Number(item.quantity || 1) }, { redirectOn401: false });
        MFApi.toast('Added saved item to your cart!', 'success');
      }
    } catch (e) {
      MFApi.toast(e.message || 'Could not restore pending cart item.', 'warning');
    }
  }

  function bindAddToCartButtons() {
    document.addEventListener('click', async function (ev) {
      const btn = ev.target.closest('[data-add-to-cart]');
      if (!btn) return;
      ev.preventDefault();

      const productId = Number(btn.getAttribute('data-product-id'));
      const qtyInputId = btn.getAttribute('data-qty-input');
      const qtyInput = qtyInputId ? document.getElementById(qtyInputId) : null;
      const quantity = qtyInput ? Math.max(1, Number(qtyInput.value || 1)) : 1;

      if (!window.MF_CONFIG || !window.MF_CONFIG.loggedIn) {
        sessionStorage.setItem(PENDING_KEY, JSON.stringify({ product_id: productId, quantity }));
        const next = encodeURIComponent(location.pathname + location.search);
        location.href = MFApi.url('login.php?next=' + next);
        return;
      }

      btn.disabled = true;
      const oldHtml = btn.innerHTML;
      btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Adding...';
      try {
        const res = await MFApi.post('api/cart/add.php', { product_id: productId, quantity });
        document.querySelectorAll('[data-cart-count]').forEach(el => {
          el.textContent = String(res.total_quantity || 0);
          el.style.display = (res.total_quantity || 0) > 0 ? 'inline-flex' : 'none';
        });
        MFApi.toast('Added to cart!', 'success');
      } catch (e) {
        MFApi.toast(e.message || 'Could not add item.', 'error');
      } finally {
        btn.disabled = false;
        btn.innerHTML = oldHtml;
      }
    });
  }

  function bindPincodeCheck() {
    const form = document.getElementById('mf-pincode-form');
    if (!form) return;
    const input = document.getElementById('mf-pincode-input');
    const out = document.getElementById('mf-pincode-result');
    form.addEventListener('submit', async function (ev) {
      ev.preventDefault();
      const pin = (input.value || '').trim();
      if (!/^[1-9]\d{5}$/.test(pin)) {
        out.innerHTML = '<div class="text-danger small mt-2">Enter a valid 6-digit Indian pincode.</div>';
        return;
      }
      out.innerHTML = '<div class="text-muted small mt-2">Checking delivery availability...</div>';
      try {
        const d = await MFApi.get('api/init/pincode.php?pincode=' + encodeURIComponent(pin), { redirectOn401: false });
        if (!d.serviceable) {
          out.innerHTML = '<div class="alert alert-warning py-2 small mt-2 mb-0">' + MFApi.esc(d.reason || 'Not serviceable.') + '</div>';
          return;
        }
        let codText = 'COD unavailable (Prepaid only)';
        if (d.cod_policy === 'full') codText = 'Cash on Delivery available';
        else if (d.cod_policy === 'advance_only') codText = 'COD available with Partial Advance';
        out.innerHTML = '<div class="alert alert-success py-2 small mt-2 mb-0">'
          + '<strong>Delivery available</strong>'
          + (d.estimated_delivery_days ? ' &middot; Est. ' + MFApi.esc(d.estimated_delivery_days) : '')
          + '<br>' + (d.prepaid_available ? 'Prepaid (Wallet/UPI/Bank) available &middot; ' : '')
          + MFApi.esc(codText) + '</div>';
      } catch (e) {
        out.innerHTML = '<div class="text-danger small mt-2">' + MFApi.esc(e.message || 'Check failed.') + '</div>';
      }
    });
  }

  document.addEventListener('DOMContentLoaded', async function () {
    bindAddToCartButtons();
    bindPincodeCheck();
    await flushPendingCartItem();
    await refreshCartBadge();
  });
})();
