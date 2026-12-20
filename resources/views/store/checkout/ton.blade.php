{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
@extends('store/layout', ['titlePrepend' => 'Pay with ' . ($quote['asset'] ?? 'TON')])

@php
    $asset = $quote['asset'] ?? 'USDT';
    $isUsdt = $asset === 'USDT';
    $amountFormatted = $quote['amount_formatted'] ?? '0';
    $memo = $quote['memo'] ?? '';
    $recipient = $quote['recipient_address'] ?? '';
    $tonUri = $quote['ton_uri'] ?? '';
    $tonkeeperUrl = $quote['tonkeeper_url'] ?? '';
    $expiresAtUnix = (int) ($quote['expires_at_unix'] ?? (time() + 1800));
@endphp

@section('content')
    @include('store.header')
    <style>
        .ton-pay__head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
        .ton-pay__head .store-text--title { margin: 0; }
        .ton-pay__tabs { display: inline-flex; padding: 3px; border-radius: 999px; background: hsl(var(--hsl-b5)); }
        .ton-pay__tab { padding: 6px 16px; border-radius: 999px; font-size: 13px; font-weight: 600; color: hsl(var(--hsl-c2)); }
        .ton-pay__tab:hover { color: hsl(var(--hsl-c1)); text-decoration: none; }
        .ton-pay__tab--active, .ton-pay__tab--active:hover { background: hsl(var(--hsl-h1)); color: hsl(var(--hsl-b6)); }

        .ton-pay__notice { margin-bottom: 20px; padding: 12px 16px; border-radius: 10px; background: hsl(var(--hsl-b4)); border-left: 4px solid hsl(var(--hsl-orange-1)); font-size: 13px; line-height: 1.6; }
        .ton-pay__notice-title { font-weight: 700; color: hsl(var(--hsl-orange-1)); }
        .ton-pay__notice ul { margin: 6px 0 0; padding-left: 18px; }

        .ton-pay__grid { display: grid; grid-template-columns: minmax(250px, 1fr) minmax(300px, 1.5fr); gap: 20px; align-items: start; }
        .ton-pay__card { background: hsl(var(--hsl-b4)); border-radius: 10px; padding: 20px; }
        .ton-pay__card--qr { text-align: center; display: grid; gap: 14px; justify-items: center; }
        .ton-pay__qr { width: 100%; max-width: 220px; padding: 12px; border-radius: 10px; background: #fff; }
        .ton-pay__qr svg { width: 100%; height: auto; display: block; }
        .ton-pay__hint { margin: 0; font-size: 12px; color: hsl(var(--hsl-c2)); line-height: 1.5; }
        .ton-pay__wallets { display: grid; gap: 8px; width: 100%; }
        .ton-pay__wallets .btn-osu-big { width: 100%; justify-content: center; }

        .ton-pay__meta { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px solid hsl(var(--hsl-b5)); font-size: 13px; color: hsl(var(--hsl-c2)); }
        .ton-pay__meta strong { color: hsl(var(--hsl-c1)); }
        .ton-pay__field { margin-bottom: 16px; }
        .ton-pay__label { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; font-size: 12px; font-weight: 600; color: hsl(var(--hsl-c2)); }
        .ton-pay__required { padding: 1px 8px; border-radius: 999px; font-size: 11px; background: hsl(var(--hsl-h1)); color: hsl(var(--hsl-b6)); }
        .ton-pay__row { display: flex; gap: 8px; align-items: center; }
        .ton-pay__value { flex: 1; min-width: 0; padding: 9px 12px; border: 2px solid transparent; border-radius: 6px; background: hsl(var(--hsl-b2)); color: hsl(var(--hsl-c1)); font-family: monospace; font-size: 13px; }
        .ton-pay__value--big { font-size: 16px; font-weight: 700; }
        .ton-pay__value--memo { border-color: hsl(var(--hsl-h1)); color: hsl(var(--hsl-h1)); }

        .ton-pay__status { display: flex; gap: 10px; align-items: center; margin: 4px 0 16px; padding: 10px 12px; border-radius: 6px; background: hsl(var(--hsl-b5)); font-size: 13px; }
        .ton-pay__status--ok { background: hsla(var(--hsl-lime-1), 0.2); }
        .ton-pay__status--warn { background: hsla(var(--hsl-orange-1), 0.2); }
        .ton-pay__actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }

        .ton-pay__footer { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-top: 20px; padding-top: 16px; border-top: 1px solid hsl(var(--hsl-b5)); }

        @media (max-width: 899px) {
            .ton-pay__grid { grid-template-columns: 1fr; }
            .ton-pay__card { padding: 16px; }
        }
    </style>
    <div class="osu-page osu-page--store">
        <div class="store-page">
            <div class="ton-pay__head">
                <h1 class="store-text store-text--title">
                    Pay with {{ $isUsdt ? 'USDT (TON Network)' : 'TON (Toncoin)' }}
                </h1>

                <div class="ton-pay__tabs">
                    <a class="ton-pay__tab {{ $isUsdt ? 'ton-pay__tab--active' : '' }}" href="{{ route('store.checkout.tomyum.ton-show', ['checkout' => $order->getKey(), 'asset' => 'USDT']) }}">USDT</a>
                    <a class="ton-pay__tab {{ !$isUsdt ? 'ton-pay__tab--active' : '' }}" href="{{ route('store.checkout.tomyum.ton-show', ['checkout' => $order->getKey(), 'asset' => 'TON']) }}">TON</a>
                </div>
            </div>

            @if (session()->has('ton.status.message'))
                <ul class="store-page__alert store-page__alert--with-margin-bottom">
                    <li>{{ session('ton.status.message') }}</li>
                </ul>
            @endif

            <div class="ton-pay__notice">
                <span class="ton-pay__notice-title"><i class="fas fa-exclamation-triangle"></i> Important before sending</span>
                <ul>
                    <li>Use <strong>TON Network (The Open Network)</strong> only. {{ $isUsdt ? 'Do NOT send USDT over TRC-20, ERC-20, or BEP-20.' : 'Send native Toncoin (TON) only.' }}</li>
                    <li>You <strong>must include the exact comment / memo</strong> (<code>{{ $memo }}</code>) so your order #{{ $order->getKey() }} is matched automatically.</li>
                    <li>If sending from an exchange (Bybit, OKX, Telegram Wallet / Walt), make sure the <strong>received amount after withdrawal fee</strong> is at least <strong>{{ $amountFormatted }} {{ $asset }}</strong>.</li>
                </ul>
            </div>

            <div class="ton-pay__grid">
                {{-- Left column: QR code + 1-tap wallet deep links --}}
                <div class="ton-pay__card ton-pay__card--qr">
                    <div class="ton-pay__qr js-ton-qr">
                        {!! $qrSvg !!}
                    </div>

                    <p class="ton-pay__hint">
                        Scan with Telegram Wallet, Tonkeeper, or MyTonWallet (pre-fills address, amount &amp; memo)
                    </p>

                    <div class="ton-pay__wallets">
                        <a class="btn-osu-big btn-osu-big--rounded-thin" href="{{ $tonUri }}">
                            <i class="fas fa-wallet"></i>&nbsp; Open in TON wallet app
                        </a>
                        <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ $tonkeeperUrl }}" target="_blank" rel="noopener noreferrer">
                            <i class="fas fa-external-link-alt"></i>&nbsp; Open in Tonkeeper
                        </a>
                    </div>
                </div>

                {{-- Right column: Copyable fields + countdown + auto-verification --}}
                <div class="ton-pay__card">
                    <div class="ton-pay__meta">
                        <span>Order <strong>#{{ $order->getKey() }}</strong> &middot; <strong>{{ currency($order->getTotal()) }}</strong></span>
                        <span><i class="far fa-clock"></i> Rate locked for <strong id="js-ton-countdown">--:--</strong></span>
                    </div>

                    <div class="ton-pay__field">
                        <div class="ton-pay__label">1. Recipient TON wallet address</div>
                        <div class="ton-pay__row">
                            <input class="ton-pay__value" type="text" readonly value="{{ $recipient }}">
                            <button type="button" class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary js-copy-btn" data-copy="{{ $recipient }}">Copy</button>
                        </div>
                    </div>

                    <div class="ton-pay__field">
                        <div class="ton-pay__label">2. Exact amount ({{ $asset }})</div>
                        <div class="ton-pay__row">
                            <input class="ton-pay__value ton-pay__value--big" type="text" readonly value="{{ $amountFormatted }}">
                            <button type="button" class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary js-copy-btn" data-copy="{{ $amountFormatted }}">Copy</button>
                        </div>
                    </div>

                    <div class="ton-pay__field">
                        <div class="ton-pay__label">3. Comment / memo <span class="ton-pay__required">required</span></div>
                        <div class="ton-pay__row">
                            <input class="ton-pay__value ton-pay__value--big ton-pay__value--memo" type="text" readonly value="{{ $memo }}">
                            <button type="button" class="btn-osu-big btn-osu-big--rounded-thin js-copy-btn" data-copy="{{ $memo }}">Copy</button>
                        </div>
                    </div>

                    {{-- Live status indicator --}}
                    <div id="js-ton-status-box" class="ton-pay__status">
                        <i class="fas fa-sync-alt fa-spin"></i>
                        <span id="js-ton-status-text">Waiting for your {{ $asset }} transfer on TON mainnet (checking automatically every 8s)…</span>
                    </div>

                    <div class="ton-pay__actions">
                        <form method="POST" action="{{ route('store.checkout.tomyum.ton-verify', ['checkout' => $order->getKey()]) }}" id="js-ton-verify-form" data-turbo="false" style="margin: 0">
                            @csrf
                            <input type="hidden" name="asset" value="{{ $asset }}">
                            <button type="submit" id="js-ton-verify-btn" class="btn-osu-big btn-osu-big--rounded-thin">I've sent it — Check payment now</button>
                        </form>

                        <a href="{{ route('store.checkout.tomyum.ton-show', ['checkout' => $order->getKey(), 'asset' => $asset, 'refresh' => 1]) }}"
                           id="js-ton-refresh-link"
                           class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary"
                           style="display: none">
                            Refresh quote
                        </a>
                    </div>
                </div>
            </div>

            <div class="ton-pay__footer">
                <form method="POST" action="{{ route('store.checkout.tomyum.ton-cancel', ['checkout' => $order->getKey()]) }}" data-turbo="false" style="margin: 0">
                    @csrf
                    <button type="submit" class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary">
                        <i class="fas fa-arrow-left"></i>&nbsp; Choose another payment method
                    </button>
                </form>

                <p class="ton-pay__hint">
                    Even if you close this tab after sending, your order completes automatically within ~30 seconds.
                </p>
            </div>
        </div>
    </div>

    <script>
        (function () {
            // 1-click Copy buttons
            document.querySelectorAll('.js-copy-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var value = btn.getAttribute('data-copy') || '';
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(value);
                    } else {
                        var tmp = document.createElement('textarea');
                        tmp.value = value;
                        document.body.appendChild(tmp);
                        tmp.select();
                        document.execCommand('copy');
                        document.body.removeChild(tmp);
                    }
                    var orig = btn.textContent;
                    btn.textContent = 'Copied!';
                    setTimeout(function () { btn.textContent = orig; }, 1400);
                });
            });

            // Countdown timer
            var expiresAt = {{ $expiresAtUnix }};
            var countdownEl = document.getElementById('js-ton-countdown');
            var refreshLink = document.getElementById('js-ton-refresh-link');
            function tickCountdown() {
                var left = Math.max(0, expiresAt - Math.floor(Date.now() / 1000));
                var mins = String(Math.floor(left / 60)).padStart(2, '0');
                var secs = String(left % 60).padStart(2, '0');
                if (countdownEl) {
                    countdownEl.textContent = left > 0 ? (mins + ':' + secs) : 'Expired';
                }
                if (left === 0 && refreshLink) {
                    refreshLink.style.display = '';
                }
            }
            tickCountdown();
            setInterval(tickCountdown, 1000);

            // Auto-poll & AJAX check
            var verifyForm = document.getElementById('js-ton-verify-form');
            var verifyBtn = document.getElementById('js-ton-verify-btn');
            var statusText = document.getElementById('js-ton-status-text');
            var statusBox = document.getElementById('js-ton-status-box');
            var checking = false;

            function checkPayment(manual) {
                if (checking || !verifyForm) return;
                checking = true;
                if (manual && verifyBtn) {
                    verifyBtn.disabled = true;
                    verifyBtn.textContent = 'Checking blockchain…';
                }
                var csrf = verifyForm.querySelector('[name="_token"]');
                fetch(verifyForm.action, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrf ? csrf.value : ''
                    },
                    body: JSON.stringify({ asset: '{{ $asset }}' }),
                    credentials: 'same-origin'
                })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data && data.status === 'paid' && data.redirect) {
                        if (statusText) statusText.textContent = 'Payment confirmed on TON! Redirecting to your receipt…';
                        if (statusBox) statusBox.className = 'ton-pay__status ton-pay__status--ok';
                        window.location.href = data.redirect;
                        return;
                    }
                    if (data && data.status === 'underpaid' && data.message) {
                        if (statusText) statusText.textContent = data.message;
                        if (statusBox) statusBox.className = 'ton-pay__status ton-pay__status--warn';
                    } else if (data && data.status === 'expired') {
                        if (statusText) statusText.textContent = data.message || 'Quote expired. Click Refresh Quote for a fresh rate.';
                        if (refreshLink) refreshLink.style.display = '';
                    } else if (manual && statusText) {
                        statusText.textContent = (data && data.message)
                            ? data.message
                            : 'No confirmed transfer seen yet — TON blocks finalize in ~5–15s. Still watching automatically…';
                    }
                })
                .catch(function () {})
                .finally(function () {
                    checking = false;
                    if (manual && verifyBtn) {
                        verifyBtn.disabled = false;
                        verifyBtn.textContent = "I've sent it — Check payment now";
                    }
                });
            }

            if (verifyForm) {
                verifyForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    checkPayment(true);
                });
            }

            setInterval(function () { checkPayment(false); }, 8000);
        })();
    </script>
@endsection
