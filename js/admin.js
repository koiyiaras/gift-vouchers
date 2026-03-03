/* Gift Vouchers — Admin JS
   Drag-and-drop layout editor for voucher template field positioning */
(function($){
'use strict';

// ── Only run editor if config is present ────────────────────────────
if (typeof window.gvEditorConfig === 'undefined') return;

const cfg     = window.gvEditorConfig;
const canvas  = document.getElementById('gv-editor-canvas');
if (!canvas) return;

const outer   = document.getElementById('gv-canvas-outer');
const overlays= document.getElementById('gv-field-overlays');
const ctx     = canvas.getContext('2d');

// Current state: positions stored as % of image W/H
const state = {};

// Field display samples
const SAMPLES = {
    voucher_code : '#GV-XXXXXXX',
    amount       : '€150',
     greeting     : [
        '"Very special Greetings to our',
        'wonderful daughter for your special day!', 
        'Happy Birthday!"'
    ],
    recipient    : 'To: Maria',
    sender       : 'From: George',
    conditions    : 'This voucher has no expiration date...',
};

let activeField = null;
let imgNatW = 1, imgNatH = 1;
let scaleX  = 1, scaleY  = 1;

// ── Load image ───────────────────────────────────────────────────────
const img = new Image();

fetch(cfg.imageUrl)
    .then(r => {
        if (!r.ok) throw new Error('Image load failed');
        return r.blob();
    })
    .then(blob => {
        const url = URL.createObjectURL(blob);
        img.onload = () => {
            URL.revokeObjectURL(url);
            imgNatW = img.naturalWidth;
            imgNatH = img.naturalHeight;
            initEditor();
        };
        img.src = url;
    })
    .catch(err => {
        console.error('Editor image load error:', err);
        document.getElementById('gv-layout-editor').insertAdjacentHTML('afterbegin',
            '<div class="notice notice-error"><p>⚠ Could not load template image for editor preview.</p></div>');
    });

function initEditor() {
    // Initialise state from saved positions or defaults
    Object.keys(cfg.fields).forEach(field => {
        const saved = cfg.positions[field] || {};
        const def   = cfg.fields[field];
        state[field] = {
            x     : saved.x     !== undefined ? saved.x     : getDefaultX(field),
            y     : saved.y     !== undefined ? saved.y     : getDefaultY(field),
            size  : saved.size  !== undefined ? saved.size  : def.defSize  / 100,
            color : saved.color !== undefined ? saved.color : def.defColor,
            align : saved.align !== undefined ? saved.align : def.defAlign,
            maxW  : saved.maxW  !== undefined ? saved.maxW  : 0.44,
        };
    });

    resizeCanvas();
    drawCanvas();
    buildOverlays();

    window.addEventListener('resize', () => {
        resizeCanvas();
        drawCanvas();
        repositionOverlays();
    });
}

function getDefaultX(field) {
    const defaults = { voucher_code:0.97, amount:0.76, greeting:0.76, recipient:0.76, sender:0.76 };
    return defaults[field] ?? 0.76;
}
function getDefaultY(field) {
    const defaults = { voucher_code:0.09, amount:0.46, greeting:0.57, recipient:0.70, sender:0.76 };
    return defaults[field] ?? 0.5;
}

// ── Canvas sizing ─────────────────────────────────────────────────────
function resizeCanvas() {
    const maxW   = outer.clientWidth;
    const aspect = imgNatH / imgNatW;
    canvas.width  = maxW;
    canvas.height = Math.round(maxW * aspect);
    scaleX = canvas.width  / imgNatW;
    scaleY = canvas.height / imgNatH;
}

// ── Draw background image + text previews ───────────────────────────
function drawCanvas() {
    ctx.clearRect(0,0,canvas.width,canvas.height);
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

    Object.entries(state).forEach(([field, s]) => {
        if (field === activeField) return; // active field rendered as overlay
        drawFieldText(ctx, field, s, canvas.width, canvas.height, false);
    });
}

function drawFieldText(context, field, s, W, H, isOverlay) {
    context.save();
    const fontSize = W * s.size;
    const isGreeting = (field === 'greeting');
    context.font      = (isGreeting ? 'italic ' : '') + `${fontSize}px ${isGreeting ? 'Georgia,serif' : 'Arial,sans-serif'}`;
    context.fillStyle = s.color || '#ffffff';
    context.textAlign = s.align || 'center';

    const x = W * s.x;
    const y = H * s.y;
    const sample = SAMPLES[field] || field;

    // Subtle drop-shadow so text is visible on any background
    if (!isOverlay) {
        context.shadowColor   = 'rgba(0,0,0,0.6)';
        context.shadowBlur    = 4;
        context.shadowOffsetX = 1;
        context.shadowOffsetY = 1;
    }
    if (Array.isArray(sample)) {
    const lineHeight = fontSize * 1.2;
    sample.forEach((line, index) => {
        const lineY = y + (index * lineHeight);
        context.fillText(line, x, lineY);
    });
    } else {
        context.fillText(sample, x, y);
    }
    context.restore();
}

// ── Build draggable overlay divs ──────────────────────────────────────
function buildOverlays() {
    overlays.innerHTML = '';
    Object.entries(cfg.fields).forEach(([field, fDef]) => {
        const el = document.createElement('div');
        el.className   = 'gv-overlay-label';
        el.id          = 'gv-overlay-' + field;
        el.dataset.field = field;
        el.textContent = fDef.icon + ' ' + fDef.label;
        el.title       = 'Drag to reposition';
        overlays.appendChild(el);
        makeDraggable(el, field);
    });
    repositionOverlays();
}

function repositionOverlays() {
    Object.keys(cfg.fields).forEach(field => {
        const el = document.getElementById('gv-overlay-' + field);
        if (!el) return;
        const s  = state[field];
        const px = s.x * canvas.width;
        const py = s.y * canvas.height;
        el.style.left = px + 'px';
        el.style.top  = py + 'px';
    });
}

// ── Drag logic ────────────────────────────────────────────────────────
function makeDraggable(el, field) {
    let startX, startY, startLeft, startTop;

    el.addEventListener('mousedown', onMouseDown);
    el.addEventListener('touchstart', onTouchStart, {passive:false});

    function onMouseDown(e) {
        e.preventDefault();
        selectField(field);
        startX   = e.clientX;
        startY   = e.clientY;
        startLeft= parseFloat(el.style.left) || 0;
        startTop = parseFloat(el.style.top)  || 0;
        document.addEventListener('mousemove', onMouseMove);
        document.addEventListener('mouseup',   onMouseUp);
    }
    function onTouchStart(e) {
        e.preventDefault();
        selectField(field);
        const t  = e.touches[0];
        startX   = t.clientX;
        startY   = t.clientY;
        startLeft= parseFloat(el.style.left) || 0;
        startTop = parseFloat(el.style.top)  || 0;
        document.addEventListener('touchmove', onTouchMove, {passive:false});
        document.addEventListener('touchend',  onTouchEnd);
    }

    function move(dx, dy) {
        const newLeft = Math.max(0, Math.min(canvas.width,  startLeft + dx));
        const newTop  = Math.max(0, Math.min(canvas.height, startTop  + dy));
        el.style.left = newLeft + 'px';
        el.style.top  = newTop  + 'px';
        state[field].x = newLeft / canvas.width;
        state[field].y = newTop  / canvas.height;
        drawCanvas();
    }

    function onMouseMove(e) { move(e.clientX-startX, e.clientY-startY); }
    function onTouchMove(e) { e.preventDefault(); const t=e.touches[0]; move(t.clientX-startX,t.clientY-startY); }
    function onMouseUp()  { document.removeEventListener('mousemove',onMouseMove); document.removeEventListener('mouseup',onMouseUp); }
    function onTouchEnd() { document.removeEventListener('touchmove',onTouchMove); document.removeEventListener('touchend',onTouchEnd); }
}

// ── Select field (highlight + show controls) ─────────────────────────
function selectField(field) {
    activeField = field;

    // Highlight overlay labels
    document.querySelectorAll('.gv-overlay-label').forEach(el => {
        el.classList.toggle('gv-overlay-active', el.dataset.field === field);
    });

    // Show/hide right-panel settings
    document.querySelectorAll('.gv-field-row-ctrl').forEach(row => {
        const isActive = row.dataset.field === field;
        row.classList.toggle('gv-ctrl-active', isActive);
        const settings = row.querySelector('.gv-field-settings');
        if (settings) settings.style.display = isActive ? 'block' : 'none';
    });

    drawCanvas();
}

// Also allow clicking the pill buttons in the panel
$(document).on('click', '.gv-field-pill', function() {
    selectField($(this).data('field'));
});

// ── Control panel events ──────────────────────────────────────────────
$(document).on('input change', '.gv-size-range', function() {
    const field = $(this).data('field');
    const val   = parseFloat($(this).val());
    state[field].size = val / 100;
    $(this).siblings('.gv-size-val').text(val.toFixed(1) + '%');
    drawCanvas();
    repositionOverlays();
});

$(document).on('input change', '.gv-color-pick', function() {
    const field = $(this).data('field');
    state[field].color = $(this).val();
    drawCanvas();
});

$(document).on('change', '.gv-align-sel', function() {
    const field = $(this).data('field');
    state[field].align = $(this).val();
    drawCanvas();
});

// ── Save layout ───────────────────────────────────────────────────────
$('#gv-save-layout').on('click', function() {
    const btn    = $(this);
    const status = $('#gv-save-status');
    btn.prop('disabled', true).text('Saving…');
    status.text('').removeClass('gv-status-ok gv-status-err');

    $.post(gvAdminParams.ajaxUrl, {
        action:    'gv_save_layout',
        nonce:     gvAdminParams.nonce,
        filename:  cfg.templateFile,
        positions: JSON.stringify(state),
    }, function(res) {
        if (res.success) {
            status.text('✓ ' + res.data.message).addClass('gv-status-ok');
            btn.text('💾 Save Layout');
        } else {
            status.text('✗ ' + (res.data.message||'Error')).addClass('gv-status-err');
            btn.text('💾 Save Layout');
        }
        btn.prop('disabled', false);
    }).fail(function() {
        status.text('✗ Network error.').addClass('gv-status-err');
        btn.prop('disabled', false).text('💾 Save Layout');
    });
});

})(jQuery);
