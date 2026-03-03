(function ($) {
    'use strict';

    // ── Read intent ID from URL ───────────────────────────────────
    const urlParams = new URLSearchParams(window.location.search);
    const intentId  = urlParams.get('ref');

    // ── FRONTEND ONLY: If ref exists, fetch voucher ──────────────
    if (intentId && typeof gvVoucherParams !== 'undefined') {
        fetch(gvVoucherParams.ajaxUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                action:   'gv_get_voucher_data',
                nonce:    gvVoucherParams.nonce,
                intentId: intentId,
            }),
        })
        .then(r => r.json())
        .then(json => {
            if (!json.success) return showErrorState(json.data.message || 'Could not verify payment.');
            renderVoucher(json.data);
        })
        .catch(() => showErrorState('Network error. Please try again.'));
    }

    function renderVoucher(data) {
        if (!data.imageBase64) return showErrorState('Voucher image not available. Please contact us.');
        const img = new Image();
        img.onload  = () => drawVoucherOnCanvas(img, data);
        img.onerror = () => showErrorState('Could not load voucher image. Please contact us.');
        img.src = data.imageBase64;
    }

    // ════════════════════════════════════════════════════════════════
    // THEME DECORATIONS — drawn on canvas using emoji/unicode art
    // Icons are sized and positioned as % of canvas dimensions
    // ════════════════════════════════════════════════════════════════
    const THEMES = {
        none: [],
        christmas: [
            // Top & bottom border of small trees and stars
            { emoji:'🎄', positions:[[0.03,0.06],[0.12,0.04],[0.88,0.04],[0.97,0.06]] },
            { emoji:'⭐', positions:[[0.07,0.05],[0.25,0.03],[0.50,0.03],[0.75,0.03],[0.93,0.05]] },
            { emoji:'🎄', positions:[[0.03,0.92],[0.12,0.94],[0.88,0.94],[0.97,0.92]] },
            { emoji:'🔴', positions:[[0.18,0.05],[0.38,0.04],[0.62,0.04],[0.82,0.05]] }, // baubles
        ],
        valentines: [
            { emoji:'❤️', positions:[[0.03,0.05],[0.10,0.08],[0.90,0.05],[0.97,0.08]] },
            { emoji:'💕', positions:[[0.05,0.92],[0.15,0.95],[0.85,0.95],[0.95,0.92]] },
            { emoji:'🌹', positions:[[0.01,0.45],[0.99,0.45]] },
            { emoji:'❤️', positions:[[0.5,0.03],[0.25,0.96],[0.75,0.96]] },
        ],
        birthday: [
            { emoji:'🎂', positions:[[0.03,0.06],[0.97,0.06]] },
            { emoji:'🎁', positions:[[0.03,0.90],[0.97,0.90]] },
            { emoji:'🎈', positions:[[0.08,0.04],[0.92,0.04],[0.06,0.92],[0.94,0.92]] },
            { emoji:'🎉', positions:[[0.5,0.04],[0.5,0.94]] },
            { emoji:'✨', positions:[[0.20,0.03],[0.80,0.03],[0.20,0.96],[0.80,0.96]] },
        ],
    };

    function drawTheme(ctx, W, H, theme) {
        if (!theme || theme === 'none') return;
        const defs = THEMES[theme];
        if (!defs) return;
        const iconSize = Math.round(W * 0.038); // ~3.8% of width
        ctx.font      = `${iconSize}px serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        defs.forEach(group => {
            group.positions.forEach(([px, py]) => {
                ctx.save();
                ctx.globalAlpha = 0.82;
                ctx.fillText(group.emoji, W * px, H * py);
                ctx.restore();
            });
        });
    }

    function drawVoucherOnCanvas(img, data) {
        const canvas = document.getElementById('gv-voucher-canvas');
        if (!canvas) { console.error('Canvas not found'); return; }
        const ctx = canvas.getContext('2d');
        const W   = img.naturalWidth;
        const H   = img.naturalHeight;
        canvas.width  = W;
        canvas.height = H;

        ctx.drawImage(img, 0, 0, W, H);

        // Draw theme decorations BEHIND text
        drawTheme(ctx, W, H, data.theme || 'none');

        const pos    = data.fieldPositions || {};
        const symMap = { EUR: '€', USD: '$', GBP: '£' };
        const symbol = symMap[data.currency] || data.currency || '';

        // ── Voucher code ─────────────────────────────────────────
        const codePos = pos.voucher_code || { x:0.97, y:0.09, size:0.022, align:'right', color:'#ffffff' };
        ctx.save();
        ctx.font      = `bold ${W * codePos.size}px Arial, sans-serif`;
        ctx.fillStyle = codePos.color || '#ffffff';
        ctx.textAlign = codePos.align || 'right';
        ctx.textBaseline = 'middle';
        ctx.fillText('#' + data.voucher_code, W * codePos.x, H * codePos.y);
        ctx.restore();

        /*/ ── Amount OR value label ─────────────────────────────────Del after checking new approach
        const amtPos = pos.amount || { x:0.76, y:0.46, size:0.115, align:'center', color:'#ffffff' };
        ctx.save();
        ctx.fillStyle    = amtPos.color || '#ffffff';
        ctx.textAlign    = amtPos.align || 'center';
        ctx.textBaseline = 'middle';
        if ((data.voucher_type === 'custom' || data.voucher_type === 'promo') && data.value_label) {
            const labelLen = data.value_label.length;
            const scaledSz = labelLen > 12 ? amtPos.size * 0.55 : amtPos.size * 0.75;
            ctx.font = `bold ${W * scaledSz}px Arial, sans-serif`;
            const maxW  = W * 0.42;
            const lines = wrapText(ctx, data.value_label, maxW);
            const lineH = W * scaledSz * 1.2;
            const startY = H * amtPos.y - ((lines.length - 1) * lineH / 2);
            lines.forEach((l, i) => ctx.fillText(l, W * amtPos.x, startY + i * lineH));
        } else {
            ctx.font = `bold ${W * amtPos.size}px Arial, sans-serif`;
            ctx.fillText(symbol + parseFloat(data.amount || 0).toFixed(0), W * amtPos.x, H * amtPos.y);
        }
        ctx.restore();*/

        // ── Amount OR value label ─────────────────────────────────
        const amtPos = pos.amount || { x:0.76, y:0.46, size:0.115, align:'center', color:'#ffffff' };
        ctx.save();
        ctx.fillStyle    = amtPos.color || '#ffffff';
        ctx.textAlign    = amtPos.align || 'center';
        ctx.textBaseline = 'middle';

        if ((data.voucher_type === 'custom' || data.voucher_type === 'promo') && data.value_label) {
            const labelLen = data.value_label.length;
            
            // Progressive scaling based on character count
            let scaledSz;
            let lineHeightMultiplier;
            let maxWidthMultiplier;
            
            if (labelLen <= 12) {
                // Short text
                scaledSz = amtPos.size * 0.75;
                lineHeightMultiplier = 1.2;
                maxWidthMultiplier = 0.42;
            } else {
                // Progressive reduction for longer text
                // Base reduction starts at 12 chars with 0.55 multiplier
                const baseMultiplier = 0.55;
                const excessChars = labelLen - 12;
                
                // Additional reduction: 2% per character over 12, up to 60% max total reduction
                const additionalReduction = Math.min(excessChars * 0.02, 0.6);
                const totalMultiplier = Math.max(baseMultiplier - additionalReduction, 0.25);
                
                scaledSz = amtPos.size * totalMultiplier;
                
                // Adjust line height based on font size (tighter for smaller fonts)
                lineHeightMultiplier = 1.2 - (additionalReduction * 0.3);
                lineHeightMultiplier = Math.max(lineHeightMultiplier, 1.05); // Don't go below 1.05
                
                // Adjust max width for very long text
                maxWidthMultiplier = 0.42 - (additionalReduction * 0.1);
                maxWidthMultiplier = Math.max(maxWidthMultiplier, 0.35); // Don't go below 0.35
            }
            
            ctx.font = `bold ${W * scaledSz}px Arial, sans-serif`;
            
            const maxW = W * maxWidthMultiplier;
            const lines = wrapText(ctx, data.value_label, maxW);
            const lineH = W * scaledSz * lineHeightMultiplier;
            const startY = H * amtPos.y - ((lines.length - 1) * lineH / 2);
            
            lines.forEach((l, i) => ctx.fillText(l, W * amtPos.x, startY + i * lineH));
        } else {
            ctx.font = `bold ${W * amtPos.size}px Arial, sans-serif`;
            ctx.fillText(symbol + parseFloat(data.amount || 0).toFixed(0), W * amtPos.x, H * amtPos.y);
        }
        ctx.restore();

        // ── Greeting ─────────────────────────────────────────────
        if (data.greeting) {
            const gp = pos.greeting || { x:0.76, y:0.57, size:0.030, align:'center', color:'rgba(255,255,255,0.92)', maxW:0.44 };
            ctx.save();
            ctx.font         = `italic ${W * gp.size}px Georgia, serif`;
            ctx.fillStyle    = gp.color || 'rgba(255,255,255,0.92)';
            ctx.textAlign    = gp.align || 'center';
            ctx.textBaseline = 'middle';
            const lh = W * gp.size * 1.2;
            wrapText(ctx, '\u201C' + data.greeting + '\u201D', W * (gp.maxW || 0.44))
                .forEach((l, i) => ctx.fillText(l, W * gp.x, H * gp.y + i * lh));
            ctx.restore();
        }

        // ── Recipient ────────────────────────────────────────────
        if (data.recipient) {
            const rp = pos.recipient || { x:0.76, y:0.70, size:0.02, align:'center', color:'#ffffff' };
            ctx.save();
            ctx.font      = `${W * rp.size}px Arial, sans-serif`;
            ctx.fillStyle = rp.color || '#ffffff';
            ctx.textAlign = rp.align || 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText('To: ' + data.recipient, W * rp.x, H * rp.y);
            ctx.restore();
        }

        // ── Sender ───────────────────────────────────────────────
        if (data.sender) {
            const sp = pos.sender || { x:0.76, y:0.76, size:0.02, align:'center', color:'#ffffff' };
            ctx.save();
            ctx.font      = `${W * sp.size}px Arial, sans-serif`;
            ctx.fillStyle = sp.color || '#ffffff';
            ctx.textAlign = sp.align || 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText('From: ' + data.sender, W * sp.x, H * sp.y);
            ctx.restore();
        }

        // ── Conditions ───────────────────────────────────────────
        // Use data.conditions if provided, otherwise use default_condition
        const conditionsText = data.conditions || data.default_condition || '';
        if (conditionsText) {
            const cp = pos.conditions || { x:0.76, y:0.88, size:0.018, align:'center', color:'#000000', maxW:0.44 };
            ctx.save();
            ctx.font         = `italic ${W * cp.size}px Arial, sans-serif`;
            ctx.fillStyle    = cp.color || '#000000';
            ctx.textAlign    = cp.align || 'center';
            ctx.textBaseline = 'middle';
            const lh = W * cp.size * 1.3;
            wrapText(ctx, '* ' + conditionsText, W * (cp.maxW || 0.44))
                .forEach((l, i) => ctx.fillText(l, W * cp.x, H * cp.y + i * lh));
            ctx.restore();
        }

        // ── Finalize ─────────────────────────────────────────────
        const dataUrl = canvas.toDataURL('image/png');
        const previewEl = document.getElementById('gv-voucher-preview');
        if (previewEl) previewEl.src = dataUrl;
        const loadEl = document.getElementById('gv-loading-state');
        if (loadEl) loadEl.style.display = 'none';
        const sucEl = document.getElementById('gv-success-state');
        if (sucEl) sucEl.style.display = '';
        const dlBtn = document.getElementById('gv-download-btn');
        if (dlBtn) {
            dlBtn.addEventListener('click', function () {
                const a   = document.createElement('a');
                a.href    = dataUrl;
                a.download = 'Cyprus-Glamping-Gift-Voucher-' + (data.voucher_code || '') + '.png';
                a.click();
            });
        }
    }

    // ── Utility: word-wrap ────────────────────────────────────────
    function wrapText(ctx, text, maxWidth) {
        const words = text.split(' ');
        const lines = [];
        let line = '';
        for (let i = 0; i < words.length; i++) {
            const test = line + (line ? ' ' : '') + words[i];
            if (ctx.measureText(test).width > maxWidth && line) {
                lines.push(line);
                line = words[i];
            } else {
                line = test;
            }
        }
        if (line) lines.push(line);
        return lines;
    }

    // ── Error state ───────────────────────────────────────────────
    function showErrorState(msg) {
        const loadEl = document.getElementById('gv-loading-state');
        if (loadEl) loadEl.style.display = 'none';
        const sucEl = document.getElementById('gv-success-state');
        if (sucEl) sucEl.style.display = 'none';
        const errEl = document.getElementById('gv-error-state');
        if (errEl) { errEl.style.display = ''; }
        const detEl = document.getElementById('gv-error-detail');
        if (detEl) detEl.textContent = msg;
        if (!errEl) { console.error('Voucher Error:', msg); }
    }

    // ── Expose globally for admin Create Voucher page ─────────────
    window.drawVoucherOnCanvas = drawVoucherOnCanvas;
    window.gvWrapText          = wrapText;

})(jQuery);
