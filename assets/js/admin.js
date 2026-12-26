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
  });
})();
