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

  function bindProductZoomAndLightbox() {
    const wrap = document.getElementById('mf-prod-zoom-wrap');
    const mainImg = document.getElementById('mf-main-prod-img');
    if (!wrap || !mainImg) return;

    const thumbEls = Array.from(document.querySelectorAll('[data-thumb-src]'));
    const gallery = thumbEls.length > 0
      ? thumbEls.map(el => el.getAttribute('data-thumb-src')).filter(Boolean)
      : [mainImg.getAttribute('src')];
    let currentIdx = 0;

    const setMainImage = function (src, idx) {
      if (!src) return;
      mainImg.src = src;
      currentIdx = Math.max(0, idx);
      thumbEls.forEach((el, i) => el.classList.toggle('active', i === currentIdx));
    };

    thumbEls.forEach((el, i) => {
      el.classList.toggle('active', i === 0);
      el.addEventListener('click', function () {
        setMainImage(el.getAttribute('data-thumb-src'), i);
      });
    });

    // Smooth cursor-tracking zoom (pointer devices only)
    const canHover = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    if (canHover) {
      wrap.addEventListener('mousemove', function (ev) {
        const rect = wrap.getBoundingClientRect();
        const x = Math.max(0, Math.min(100, ((ev.clientX - rect.left) / rect.width) * 100));
        const y = Math.max(0, Math.min(100, ((ev.clientY - rect.top) / rect.height) * 100));
        mainImg.style.transformOrigin = x.toFixed(2) + '% ' + y.toFixed(2) + '%';
        wrap.classList.add('is-zooming');
      });
      wrap.addEventListener('mouseleave', function () {
        wrap.classList.remove('is-zooming');
        mainImg.style.transformOrigin = 'center center';
      });
    }

    // Fullscreen lightbox modal
    const buildLightbox = function () {
      let lb = document.getElementById('mf-lightbox');
      if (lb) return lb;
      lb = document.createElement('div');
      lb.id = 'mf-lightbox';
      lb.className = 'mf-lightbox';
      lb.setAttribute('role', 'dialog');
      lb.setAttribute('aria-modal', 'true');
      lb.setAttribute('aria-label', 'Product image preview');

      const closeBtn = document.createElement('button');
      closeBtn.type = 'button';
      closeBtn.className = 'mf-lightbox-close';
      closeBtn.setAttribute('aria-label', 'Close preview');
      closeBtn.innerHTML = '<i class="bi bi-x-lg"></i>';

      const img = document.createElement('img');
      img.className = 'mf-lightbox-img';
      img.alt = mainImg.alt || '';

      const caption = document.createElement('div');
      caption.className = 'mf-lightbox-caption';

      lb.appendChild(closeBtn);
      lb.appendChild(img);
      lb.appendChild(caption);

      if (gallery.length > 1) {
        const prevBtn = document.createElement('button');
        prevBtn.type = 'button';
        prevBtn.className = 'mf-lightbox-nav mf-lightbox-prev';
        prevBtn.setAttribute('aria-label', 'Previous image');
        prevBtn.innerHTML = '<i class="bi bi-chevron-left"></i>';
        prevBtn.addEventListener('click', function (ev) {
          ev.stopPropagation();
          setMainImage(gallery[(currentIdx - 1 + gallery.length) % gallery.length], (currentIdx - 1 + gallery.length) % gallery.length);
          updateLightbox();
        });
        const nextBtn = document.createElement('button');
        nextBtn.type = 'button';
        nextBtn.className = 'mf-lightbox-nav mf-lightbox-next';
        nextBtn.setAttribute('aria-label', 'Next image');
        nextBtn.innerHTML = '<i class="bi bi-chevron-right"></i>';
        nextBtn.addEventListener('click', function (ev) {
          ev.stopPropagation();
          setMainImage(gallery[(currentIdx + 1) % gallery.length], (currentIdx + 1) % gallery.length);
          updateLightbox();
        });
        lb.appendChild(prevBtn);
        lb.appendChild(nextBtn);
      }

      const close = function () {
        lb.classList.remove('open');
        document.body.style.overflow = '';
      };
      closeBtn.addEventListener('click', close);
      lb.addEventListener('click', function (ev) {
        if (ev.target === lb) close();
      });
      document.addEventListener('keydown', function (ev) {
        if (!lb.classList.contains('open')) return;
        if (ev.key === 'Escape') close();
        if (gallery.length > 1 && ev.key === 'ArrowRight') {
          setMainImage(gallery[(currentIdx + 1) % gallery.length], (currentIdx + 1) % gallery.length);
          updateLightbox();
        }
        if (gallery.length > 1 && ev.key === 'ArrowLeft') {
          setMainImage(gallery[(currentIdx - 1 + gallery.length) % gallery.length], (currentIdx - 1 + gallery.length) % gallery.length);
          updateLightbox();
        }
      });

      document.body.appendChild(lb);
      return lb;
    };

    const updateLightbox = function () {
      const lb = buildLightbox();
      const lbImg = lb.querySelector('.mf-lightbox-img');
      const lbCap = lb.querySelector('.mf-lightbox-caption');
      lbImg.src = mainImg.currentSrc || mainImg.src;
      lbCap.textContent = (mainImg.alt || '') + (gallery.length > 1 ? '  (' + (currentIdx + 1) + ' / ' + gallery.length + ')' : '');
    };

    wrap.addEventListener('click', function () {
      wrap.classList.remove('is-zooming');
      const lb = buildLightbox();
      updateLightbox();
      lb.classList.add('open');
      document.body.style.overflow = 'hidden';
    });
  }

  function bindScrollReveal() {
    const items = document.querySelectorAll('.mf-product-card, .mf-cat-card, .mf-blog-card');
    if (!items.length) return;
    const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduce || !('IntersectionObserver' in window)) return;

    items.forEach(el => el.classList.add('mf-reveal'));
    const io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-visible');
          io.unobserve(entry.target);
        }
      });
    }, { threshold: 0.08, rootMargin: '0px 0px -24px 0px' });
    items.forEach(el => io.observe(el));
  }

  document.addEventListener('DOMContentLoaded', async function () {
    bindAddToCartButtons();
    bindPincodeCheck();
    bindProductZoomAndLightbox();
    bindScrollReveal();
    await flushPendingCartItem();
    await refreshCartBadge();
  });
})();
