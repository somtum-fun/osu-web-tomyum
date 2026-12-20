{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: direct on-chain USDT (TON) or native TON payment (verified through payments-service). --}}
<form method="POST" action="{{ route('store.checkout.tomyum.ton', ['checkout' => $order->getKey()]) }}" class="store-payment-method js-tomyum-ton-form" data-turbo="false">
    @csrf
    <input type="hidden" name="hide_from_activity" value="0">

    <div class="store-payment-method__cell">
        <button type="submit" class="store-payment-button store-payment-button--ton" title="Pay {{ currency($order->getTotal()) }} with USDT or TON (TON Network)"></button>
    </div>

    <div class="store-payment-method__cell">
        <div class="store-text store-text--header">Pay with Crypto — USDT / TON (TON Network)</div>

        <div class="store-text store-text--block">
            Pay <span class="store-text store-text--emphasis">{{ currency($order->getTotal()) }}</span>
            directly on <span class="store-text store-text--emphasis">The Open Network (TON)</span> from Telegram Wallet (Walt), Tonkeeper, MyTonWallet, or any exchange supporting TON withdrawals — 0% gateway fee, instant automatic confirmation.
        </div>

        <div class="store-text store-text--block" style="display:flex; gap:14px; flex-wrap:wrap; align-items:center; margin-top:8px;">
            <label style="display:inline-flex; align-items:center; gap:6px; cursor:pointer; font-weight:600;">
                <input type="radio" name="asset" value="USDT" checked>
                <span>USDT (TON Network — Recommended)</span>
            </label>
            <label style="display:inline-flex; align-items:center; gap:6px; cursor:pointer; font-weight:600;">
                <input type="radio" name="asset" value="TON">
                <span>TON (Toncoin)</span>
            </label>
        </div>

        <div class="store-text store-text--block">You can also switch between USDT and TON on the next screen before sending.</div>
    </div>
</form>

<script>
    (function () {
        var form = document.querySelector('.js-tomyum-ton-form');
        if (form) {
            form.addEventListener('submit', function () {
                var hide = document.querySelector('.js-hide-from-activity');
                form.querySelector('[name="hide_from_activity"]').value = hide != null && hide.checked ? '1' : '0';
            });
        }
    })();
</script>
