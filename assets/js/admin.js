/**
 * ManasFresh Admin Panel JS helpers: confirmations + live Partial Advance calculator (Section 11.2).
 */
(function () {
  'use strict';

  document.addEventListener('DOMContentLoaded', function () {
    // Confirmation hooks
    document.querySelectorAll('[data-confirm]').forEach(function (el) {
      el.addEventListener('click', function (ev) {
        const msg = el.getAttribute('data-confirm') || 'Are you sure?';
        if (!window.confirm(msg)) {
          ev.preventDefault();
        }
      });
    });

    // Live Partial Advance calculator on Settings -> Partial Advance tab
    const calcInput = document.getElementById('pa-calc-amount');
    const calcOut = document.getElementById('pa-calc-result');
    if (calcInput && calcOut) {
      const update = function () {
        const total = Number(calcInput.value || 0);
        const typeEl = document.querySelector('[name="partial_advance_type"]');
        const valEl = document.querySelector('[name="partial_advance_value"]');
        const minAdvEl = document.querySelector('[name="partial_advance_min_amount"]');
        const minOrdEl = document.querySelector('[name="partial_advance_min_order_value"]');

        const type = typeEl ? typeEl.value : 'percent';
        const val = valEl ? Number(valEl.value || 0) : 20;
        const minAdv = minAdvEl ? Number(minAdvEl.value || 0) : 0;
        const minOrd = minOrdEl ? Number(minOrdEl.value || 0) : 0;

        if (!(total > 0) || total < minOrd) {
          calcOut.textContent = 'Not eligible (order below minimum ₹' + minOrd.toFixed(2) + ').';
          return;
        }
        let adv = type === 'percent' ? Math.ceil((total * val) / 100) : Math.round(val);
        adv = Math.max(adv, minAdv);
        if (adv >= total) {
          calcOut.textContent = 'Not eligible (advance ₹' + adv.toFixed(2) + ' ≥ order total ₹' + total.toFixed(2) + ').';
          return;
        }
        const bal = (total - adv).toFixed(2);
        calcOut.textContent = 'Advance: ₹' + adv.toFixed(2) + '  |  Balance: ₹' + bal;
      };
      calcInput.addEventListener('input', update);
      document.querySelectorAll('[name^="partial_advance_"]').forEach(el => el.addEventListener('input', update));
      update();
    }

    // Admin WhatsApp / Manual Order form controller
    const moDataEl = document.getElementById('mo-data');
    const moForm = document.getElementById('mo-form');
    if (moDataEl && moForm) {
      let moData = { addressesByUser: {}, products: [], partialAdvance: { type: 'percent', value: 20, minAmount: 100 } };
      try { moData = JSON.parse(moDataEl.textContent || '{}'); } catch (_) {}

      const modeExisting = document.getElementById('mo-mode-existing');
      const modeNew = document.getElementById('mo-mode-new');
      const existingWrap = document.getElementById('mo-existing-wrap');
      const newWrap = document.getElementById('mo-new-wrap');
      const userSelect = document.getElementById('mo-user-select');
      const savedAddrWrap = document.getElementById('mo-saved-addr-wrap');
      const addrSelect = document.getElementById('mo-address-select');
      const newAddrWrap = document.getElementById('mo-new-addr-wrap');
      const itemsList = document.getElementById('mo-items-list');
      const addItemBtn = document.getElementById('mo-add-item');
      const subtotalEl = document.getElementById('mo-subtotal-preview');
      const planEl = document.getElementById('mo-plan');
      const methodEl = document.getElementById('mo-method');
      const balModeWrap = document.getElementById('mo-balance-mode-wrap');
      const customAdvWrap = document.getElementById('mo-custom-adv-wrap');
      const customAdvEl = document.getElementById('mo-custom-adv');
      const customShipEl = document.getElementById('mo-custom-ship');
      const markPaidWrap = document.getElementById('mo-mark-paid-wrap');
      const estimateEl = document.getElementById('mo-estimate-note');

      const syncAddresses = function () {
        if (!modeExisting.checked) {
          savedAddrWrap.classList.add('d-none');
          addrSelect.value = '0';
          newAddrWrap.classList.remove('d-none');
          return;
        }
        const uid = userSelect.value;
        const list = (moData.addressesByUser && moData.addressesByUser[uid]) || [];
        addrSelect.innerHTML = '';
        const optNew = document.createElement('option');
        optNew.value = '0';
        optNew.textContent = '-- Enter new address below --';
        addrSelect.appendChild(optNew);
        if (list.length > 0) {
          list.forEach(function (a) {
            const opt = document.createElement('option');
            opt.value = String(a.id);
            opt.textContent = a.label;
            addrSelect.appendChild(opt);
          });
          savedAddrWrap.classList.remove('d-none');
          addrSelect.value = String(list[0].id);
        } else {
          savedAddrWrap.classList.add('d-none');
          addrSelect.value = '0';
        }
        newAddrWrap.classList.toggle('d-none', Number(addrSelect.value) > 0);
      };

      const syncBuyerMode = function () {
        const isExisting = modeExisting.checked;
        existingWrap.classList.toggle('d-none', !isExisting);
        newWrap.classList.toggle('d-none', isExisting);
        syncAddresses();
      };

      const syncPayment = function () {
        const isPartial = planEl.value === 'partial_advance';
        balModeWrap.classList.toggle('d-none', !isPartial);
        customAdvWrap.classList.toggle('d-none', !isPartial);
        const codOpt = methodEl.querySelector('option[value="cod"]');
        if (codOpt) {
          codOpt.disabled = isPartial;
          if (isPartial && methodEl.value === 'cod') {
            methodEl.value = 'upi';
          }
        }
        markPaidWrap.classList.toggle('d-none', methodEl.value === 'cod');
        recalc();
      };

      const recalc = function () {
        let subtotal = 0;
        itemsList.querySelectorAll('.mo-item-row').forEach(function (row) {
          const sel = row.querySelector('.mo-prod-select');
          const qty = Math.max(0, Number((row.querySelector('.mo-prod-qty') || {}).value || 0));
          const customPriceRaw = (row.querySelector('.mo-prod-price') || {}).value || '';
          const opt = sel && sel.selectedOptions ? sel.selectedOptions[0] : null;
          const basePrice = opt ? Number(opt.dataset.price || 0) : 0;
          const price = customPriceRaw.trim() !== '' ? Math.max(0, Number(customPriceRaw)) : basePrice;
          subtotal += price * qty;
        });
        const ship = customShipEl.value.trim() !== '' ? Math.max(0, Number(customShipEl.value)) : 0;
        const estTotal = subtotal + ship;
        subtotalEl.textContent = '₹' + subtotal.toFixed(2);
        if (planEl.value === 'partial_advance' && estTotal > 0) {
          const pa = moData.partialAdvance || { type: 'percent', value: 20, minAmount: 100 };
          let adv = customAdvEl.value.trim() !== ''
            ? Number(customAdvEl.value)
            : (pa.type === 'percent' ? Math.ceil((estTotal * pa.value) / 100) : Math.round(pa.value));
          if (customAdvEl.value.trim() === '') adv = Math.max(adv, pa.minAmount || 0);
          estimateEl.textContent = adv < estTotal
            ? 'Est. Advance: ₹' + adv.toFixed(2) + ' | Balance: ₹' + (estTotal - adv).toFixed(2) + (ship === 0 ? ' (+ auto shipping)' : '')
            : 'Adjust advance below order total';
        } else if (estTotal > 0) {
          estimateEl.textContent = 'Est. Total: ₹' + estTotal.toFixed(2) + (ship === 0 ? ' (+ auto shipping)' : '');
        } else {
          estimateEl.textContent = '';
        }
      };

      let rowIdx = 0;
      const addRow = function () {
        const idx = rowIdx++;
        const row = document.createElement('div');
        row.className = 'row g-2 align-items-center mo-item-row';

        const colProd = document.createElement('div');
        colProd.className = 'col-md-6';
        const sel = document.createElement('select');
        sel.className = 'form-select form-select-sm mo-prod-select';
        sel.name = 'items[' + idx + '][product_id]';
        sel.required = true;
        const blank = document.createElement('option');
        blank.value = '';
        blank.textContent = '-- Select Ayurvedic product --';
        sel.appendChild(blank);
        (moData.products || []).forEach(function (p) {
          const opt = document.createElement('option');
          opt.value = String(p.id);
          opt.dataset.price = String(p.price);
          opt.textContent = p.label;
          sel.appendChild(opt);
        });
        colProd.appendChild(sel);

        const colQty = document.createElement('div');
        colQty.className = 'col-4 col-md-2';
        const qty = document.createElement('input');
        qty.type = 'number';
        qty.min = '1';
        qty.max = '500';
        qty.value = '1';
        qty.className = 'form-control form-control-sm mo-prod-qty';
        qty.name = 'items[' + idx + '][quantity]';
        qty.placeholder = 'Qty';
        qty.required = true;
        colQty.appendChild(qty);

        const colPrice = document.createElement('div');
        colPrice.className = 'col-5 col-md-3';
        const price = document.createElement('input');
        price.type = 'number';
        price.step = '0.01';
        price.min = '0.01';
        price.className = 'form-control form-control-sm mo-prod-price';
        price.name = 'items[' + idx + '][unit_price]';
        price.placeholder = 'Custom ₹ (optional)';
        colPrice.appendChild(price);

        const colDel = document.createElement('div');
        colDel.className = 'col-3 col-md-1 text-end';
        const del = document.createElement('button');
        del.type = 'button';
        del.className = 'btn btn-sm btn-outline-danger';
        del.setAttribute('aria-label', 'Remove item');
        del.textContent = '×';
        del.addEventListener('click', function () {
          if (itemsList.querySelectorAll('.mo-item-row').length > 1) {
            row.remove();
            recalc();
          }
        });
        colDel.appendChild(del);

        row.appendChild(colProd);
        row.appendChild(colQty);
        row.appendChild(colPrice);
        row.appendChild(colDel);
        itemsList.appendChild(row);

        sel.addEventListener('change', recalc);
        qty.addEventListener('input', recalc);
        price.addEventListener('input', recalc);
      };

      modeExisting.addEventListener('change', syncBuyerMode);
      modeNew.addEventListener('change', syncBuyerMode);
      userSelect.addEventListener('change', syncAddresses);
      addrSelect.addEventListener('change', function () {
        newAddrWrap.classList.toggle('d-none', Number(addrSelect.value) > 0);
      });
      planEl.addEventListener('change', syncPayment);
      methodEl.addEventListener('change', syncPayment);
      customAdvEl.addEventListener('input', recalc);
      customShipEl.addEventListener('input', recalc);
      addItemBtn.addEventListener('click', addRow);

      addRow();
      syncBuyerMode();
      syncPayment();
    }
  });
})();
