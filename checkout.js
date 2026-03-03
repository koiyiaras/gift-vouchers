(function ($) {
    'use strict';
    if (gvParams.preloadVoucherId) {
        $('#gv-prefill-notice').show();
        $.post(gvParams.ajaxUrl, {
            action: 'gv_get_pending_voucher',
            nonce: gvParams.nonce,
            ref: gvParams.preloadVoucherId
        }, function(res) {

            if (!res.success) {
                console.error(res.data.message);
                return;
            }

            const data = res.data;

            // Set amount
            $('#gv-amount').val(data.amount).prop('readonly', true);

            // Store pending ref
            $('<input>').attr({
                type: 'hidden',
                id: 'gv-pending-ref',
                name: 'pending_ref',
                value: gvParams.preloadVoucherId
            }).appendTo('#gv-payment-form');

            // Lock note field with conditions
            if (data.conditions) {
                $('#gv-note').val(data.conditions).prop('readonly', true);
            }
        });
    }

    // ── Init Stripe ──────────────────────────────────────────────
    const stripe   = Stripe(gvParams.publishableKey);
    const elements = stripe.elements({
        fonts: [{ cssSrc: 'https://fonts.googleapis.com/css2?family=Lato:wght@400&display=swap' }]
    });

    const cardElement = elements.create('card', {
        hidePostalCode: true,
        style: {
            base: {
                fontFamily: '"Lato", sans-serif',
                fontSize: '15px',
                color: '#2c2c2c',
                '::placeholder': { color: '#bbb' },
                iconColor: '#5a9e6f',
            },
            invalid: { color: '#c0392b', iconColor: '#c0392b' },
        },
    });
    cardElement.mount('#gv-card-element');

    // ── Char counter ─────────────────────────────────────────────
    const greetingEl  = document.getElementById('gv-greeting');
    const charCounter = document.querySelector('.gv-char-count');
    if (greetingEl && charCounter) {
        greetingEl.addEventListener('input', function () {
            charCounter.textContent = this.value.length + ' / 160';
        });
    }

    // ── Mode switcher ─────────────────────────────────────────────
    const modeAmountBtn  = document.getElementById('gv-mode-amount');
    const modeRequestBtn = document.getElementById('gv-mode-request');
    const paymentForm    = document.getElementById('gv-payment-form');
    const requestForm    = document.getElementById('gv-request-form');

    function switchMode(mode) {
        if (mode === 'amount') {
            paymentForm.style.display = '';
            requestForm.style.display = 'none';
            modeAmountBtn.classList.add('gv-mode-active');
            modeRequestBtn.classList.remove('gv-mode-active');
        } else {
            paymentForm.style.display = 'none';
            requestForm.style.display = '';
            modeAmountBtn.classList.remove('gv-mode-active');
            modeRequestBtn.classList.add('gv-mode-active');
        }
    }

    if (modeAmountBtn) modeAmountBtn.addEventListener('click', () => switchMode('amount'));
    if (modeRequestBtn) modeRequestBtn.addEventListener('click', () => switchMode('request'));

    // ── Theme picker highlight ────────────────────────────────────
    document.querySelectorAll('.gv-theme-opt input').forEach(radio => {
        radio.addEventListener('change', function () {
            document.querySelectorAll('.gv-theme-opt').forEach(el => el.classList.remove('gv-theme-active'));
            this.closest('.gv-theme-opt').classList.add('gv-theme-active');
        });
    });

    // ── Pre-fill from ?voucher_id= (custom voucher payment link) ──
    const pendingRef = gvParams.preloadVoucherId || '';
    if (pendingRef && pendingRef.startsWith('custom_')) {
        // Fetch the pending voucher data to pre-fill the form
        fetch(gvParams.ajaxUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                action:   'gv_get_pending_voucher',
                nonce:    gvParams.nonce,
                ref:      pendingRef,
            }),
        })
        .then(r => r.json())
        .then(json => {
            if (!json.success) return;
            const v = json.data;
            const amountField = document.getElementById('gv-amount');
            if (amountField && v.amount > 0) {
                amountField.value    = v.amount;
                amountField.readOnly = true;
            }
            const notice = document.getElementById('gv-prefill-notice');
            if (notice) {
                notice.innerHTML = `<p>🎟 You are purchasing the custom voucher: <strong>${escHtml(v.value_label)}</strong>`
                    + (v.conditions ? `<br><em>Conditions: ${escHtml(v.conditions)}</em>` : '')
                    + `</p>`;
                notice.style.display = '';
            }
            // Store pending ref for checkout
            const hiddenRef = document.createElement('input');
            hiddenRef.type  = 'hidden';
            hiddenRef.name  = 'pending_ref';
            hiddenRef.value = pendingRef;
            hiddenRef.id    = 'gv-pending-ref';
            paymentForm.appendChild(hiddenRef);
        });
    }

    function escHtml(str) {
        return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }

    // ── Helpers ───────────────────────────────────────────────────
    function showError(msg) {
        const el = document.getElementById('gv-error-message');
        el.textContent = msg;
        el.style.display = 'block';
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    function hideError() {
        document.getElementById('gv-error-message').style.display = 'none';
    }
    function setLoading(loading) {
        const btn     = document.getElementById('gv-submit-btn');
        const btnText = btn.querySelector('.gv-btn-text');
        const spinner = btn.querySelector('.gv-btn-spinner');
        btn.disabled          = loading;
        btnText.style.display = loading ? 'none' : '';
        spinner.style.display = loading ? '' : 'none';
    }

    // ── FORM A: standard / custom-link purchase ───────────────────
    paymentForm.addEventListener('submit', async function (e) {
        e.preventDefault();
        hideError();

        const amount     = parseFloat(document.getElementById('gv-amount').value);
        const email      = document.getElementById('gv-email').value.trim();
        const greeting   = document.getElementById('gv-greeting').value.trim();
        const sender     = document.getElementById('gv-sender').value.trim();
        const recipient  = document.getElementById('gv-recipient').value.trim();
        const phone      = document.getElementById('gv-phone').value.trim();
        const noteToAdmin = document.getElementById('gv-note-to-admin').value.trim();
        const themeEl    = document.querySelector('input[name="theme"]:checked');
        const theme      = themeEl ? themeEl.value : 'none';
        const pendingRefInput = document.getElementById('gv-pending-ref');
        const pending_ref = pendingRefInput ? pendingRefInput.value : '';

        if (!amount || amount < gvParams.minAmount) {
            return showError('Please enter an amount of at least €' + gvParams.minAmount + '.');
        }

        if (!email) {
            return showError('Please enter your email address.');
        }

        if (!greeting) {
            return showError('Please add a personal greeting message.');
        }

        setLoading(true);

        try {
            const response = await fetch(gvParams.ajaxUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'gv_create_payment_intent',
                    nonce: gvParams.nonce,
                    amount: amount,
                    email: email,
                    greeting: greeting,
                    sender: sender,
                    recipient: recipient,
                    phone: phone,
                    note_to_admin: noteToAdmin,
                    theme: theme,
                    pending_ref: pending_ref
                }),
            });

            const json = await response.json();

            if (!json.success) {
                setLoading(false);
                return showError(json.data?.message || 'Server error. Please try again.');
            }

            const { clientSecret, intentId } = json.data;

            const result = await stripe.confirmCardPayment(clientSecret, {
                payment_method: {
                    card: cardElement,
                    billing_details: { email: email },
                },
            });

            if (result.error) {
                setLoading(false);
                return showError(result.error.message);
            }

            if (result.paymentIntent.status === 'succeeded') {

                await fetch(gvParams.ajaxUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({
                        action: 'gv_finalize_purchase',
                        nonce: gvParams.nonce,
                        intentId: intentId
                    }),
                });

                window.location.href =
                    gvParams.downloadUrl + '?ref=' + encodeURIComponent(intentId);
            }

        } catch (err) {
            console.error(err);
            setLoading(false);
            showError('An unexpected error occurred. Please try again.');
        }
    });
    // ── FORM B: custom voucher request ────────────────────────────
    requestForm.addEventListener('submit', async function (e) {
        e.preventDefault();
        const errEl  = document.getElementById('gv-req-error');
        const sucEl  = document.getElementById('gv-req-success');
        const btn    = document.getElementById('gv-req-submit-btn');
        errEl.style.display = 'none';
        sucEl.style.display = 'none';

        const request_desc = document.getElementById('gv-req-desc').value.trim();
        const email        = document.getElementById('gv-req-email').value.trim();
        const phone        = document.getElementById('gv-req-phone').value.trim();
        const details      = document.getElementById('gv-req-details').value.trim();

        if (!request_desc) {
            errEl.textContent = 'Please describe what you are looking for.';
            errEl.style.display = 'block';
            return;
        }
        if (!email) {
            errEl.textContent = 'Please enter your email address.';
            errEl.style.display = 'block';
            return;
        }

        btn.disabled = true;
        btn.querySelector('.gv-btn-text').style.display = 'none';
        btn.querySelector('.gv-btn-spinner').style.display = '';

        try {
            const response = await fetch(gvParams.ajaxUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'gv_submit_voucher_request',
                    nonce:  gvParams.nonce,
                    request_desc,
                    email,
                    phone,
                    details,
                }),
            });
            const json = await response.json();
            btn.disabled = false;
            btn.querySelector('.gv-btn-text').style.display = '';
            btn.querySelector('.gv-btn-spinner').style.display = 'none';

            if (!json.success) {
                errEl.textContent = json.data.message || 'Error submitting request.';
                errEl.style.display = 'block';
                return;
            }
            sucEl.innerHTML = '<strong>✓ Request received!</strong> We\'ll review it and send you a payment link at <strong>' + email + '</strong>.';
            sucEl.style.display = 'block';
            requestForm.querySelector('textarea').value = '';
            document.getElementById('gv-req-email').value = '';
            document.getElementById('gv-req-phone').value = '';
            document.getElementById('gv-req-details').value = '';
        } catch (err) {
            btn.disabled = false;
            btn.querySelector('.gv-btn-text').style.display = '';
            btn.querySelector('.gv-btn-spinner').style.display = 'none';
            errEl.textContent = 'Network error. Please try again.';
            errEl.style.display = 'block';
        }
    });

})(jQuery);
