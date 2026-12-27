<?php
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;
?>
<div class="container py-4">
    <h1 class="h2 mf-serif mb-4">Your Shopping Cart</h1>
    <div id="mf-cart-root">
        <div class="mf-card p-5 text-center text-muted">
            <div class="spinner-border spinner-border-sm me-2"></div>Loading your cart...
        </div>
    </div>
</div>
<script nonce="<?= \ManasFresh\Core\SecurityHeaders::nonce() ?>">
document.addEventListener('DOMContentLoaded', async function () {
    const root = document.getElementById('mf-cart-root');
    if (!window.MF_CONFIG.loggedIn) {
        root.innerHTML = '<div class="mf-card p-5 text-center">'
            + '<i class="bi bi-bag fs-1 text-muted d-block mb-3"></i>'
            + '<h2 class="h5 mb-2">Sign in to view your cart</h2>'
            + '<p class="text-muted mb-4">Your cart is saved securely to your account.</p>'
            + '<a class="btn btn-mf-primary px-4" href="' + MFApi.url('login.php?next=' + encodeURIComponent(location.pathname)) + '">Sign In with Mobile OTP</a>'
            + '</div>';
        return;
    }

    async function load() {
        try {
            const data = await MFApi.get('api/cart/index.php');
            document.querySelectorAll('[data-cart-count]').forEach(el => {
                el.textContent = String(data.total_quantity || 0);
                el.style.display = (data.total_quantity || 0) > 0 ? 'inline-flex' : 'none';
            });
            if (!data.items || !data.items.length) {
                root.innerHTML = '<div class="mf-card p-5 text-center">'
                    + '<i class="bi bi-bag fs-1 text-muted d-block mb-3"></i>'
                    + '<h2 class="h5 mb-2">Your cart is empty</h2>'
                    + '<a class="btn btn-mf-primary mt-2" href="' + MFApi.url('products.php') + '">Explore Organic Products</a>'
                    + '</div>';
                return;
            }
            let html = '<div class="row g-4"><div class="col-lg-8"><div class="mf-card overflow-hidden">';
            data.items.forEach(item => {
                html += '<div class="p-3 border-bottom d-flex gap-3 align-items-center flex-wrap">'
                    + '<img src="' + MFApi.esc(item.image_url) + '" alt="" class="rounded border" style="width:74px;height:74px;object-fit:cover">'
                    + '<div class="flex-grow-1 min-w-0">'
                    + '<a href="' + MFApi.esc(item.url) + '" class="fw-semibold text-decoration-none text-dark">' + MFApi.esc(item.name) + '</a>'
                    + (item.unit_label ? ' <span class="text-muted small">(' + MFApi.esc(item.unit_label) + ')</span>' : '')
                    + '<div class="small text-muted">' + MFApi.formatInr(item.unit_price) + ' each (incl. GST)</div>'
                    + (item.issue ? '<div class="text-danger small mt-1"><i class="bi bi-exclamation-circle me-1"></i>' + MFApi.esc(item.issue) + '</div>' : '')
                    + '</div>'
                    + '<div class="d-flex align-items-center gap-2">'
                    + '<input type="number" class="form-control form-control-sm" style="width:72px" min="1" max="' + Math.max(1, item.max_qty) + '" value="' + item.quantity + '" data-cart-qty="' + item.product_id + '">'
                    + '<div class="fw-semibold text-end" style="min-width:88px">' + MFApi.formatInr(item.line_total) + '</div>'
                    + '<button type="button" class="btn btn-sm btn-outline-danger" aria-label="Remove item" data-cart-remove="' + item.product_id + '"><i class="bi bi-trash"></i></button>'
                    + '</div></div>';
            });
            const waDigits = window.MF_CONFIG && window.MF_CONFIG.whatsappDigits;
            let waBtnHtml = '';
            if (waDigits) {
                const waLines = ['Namaste ' + ((window.MF_CONFIG && window.MF_CONFIG.siteName) || 'ManasFresh') + '! Here is my cart — I would like to confirm this order:'];
                data.items.forEach(it => {
                    waLines.push('• ' + it.name + (it.unit_label ? ' (' + it.unit_label + ')' : '') + ' × ' + it.quantity + ' — ' + MFApi.formatInr(it.line_total));
                });
                waLines.push('Subtotal: ' + MFApi.formatInr(data.subtotal) + ' (incl. GST)');
                waLines.push('Please share delivery charges and payment steps.');
                const waHref = 'https://wa.me/' + encodeURIComponent(waDigits) + '?text=' + encodeURIComponent(waLines.join('\n'));
                waBtnHtml = '<a href="' + MFApi.esc(waHref) + '" target="_blank" rel="noopener noreferrer" class="btn btn-mf-whatsapp w-100 mt-2"><i class="bi bi-whatsapp me-2"></i>Order via WhatsApp</a>';
            }
            html += '</div></div>'
                + '<div class="col-lg-4"><div class="mf-card p-4">'
                + '<h2 class="h5 mf-serif mb-3">Order Summary</h2>'
                + '<div class="d-flex justify-content-between mb-2"><span>Subtotal (' + data.total_quantity + ' items)</span><strong>' + MFApi.formatInr(data.subtotal) + '</strong></div>'
                + '<div class="small text-muted mb-3">Shipping &amp; GST breakdown calculated at checkout based on your pincode and payment method.</div>'
                + (data.has_issues
                    ? '<div class="alert alert-warning small">Please resolve item issues before proceeding to checkout.</div>'
                    : '<a href="' + MFApi.url('checkout.php') + '" class="btn btn-mf-primary w-100 btn-lg">Proceed to Checkout</a>')
                + waBtnHtml
                + '</div></div></div>';
            root.innerHTML = html;

            root.querySelectorAll('[data-cart-qty]').forEach(inp => {
                inp.addEventListener('change', async () => {
                    try {
                        await MFApi.patch('api/cart/update.php', { product_id: Number(inp.dataset.cartQty), quantity: Number(inp.value) });
                        load();
                    } catch (e) { MFApi.toast(e.message, 'error'); load(); }
                });
            });
            root.querySelectorAll('[data-cart-remove]').forEach(btn => {
                btn.addEventListener('click', async () => {
                    if (!confirm('Remove this item from your cart?')) return;
                    try {
                        await MFApi.del('api/cart/remove.php?product_id=' + Number(btn.dataset.cartRemove));
                        load();
                    } catch (e) { MFApi.toast(e.message, 'error'); }
                });
            });
        } catch (e) {
            root.innerHTML = '<div class="alert alert-danger">' + MFApi.esc(e.message) + '</div>';
        }
    }
    load();
});
</script>
