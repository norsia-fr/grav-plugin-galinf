/**
 * Galinf — one lightbox button (Lightbox tab, "Lightbox buttons" section).
 *
 * A button showing the lightbox's own icon and the button's name: purple
 * (pressed) = shown in the lightbox, grey = hidden. Its value is the
 * setting's boolean (btn_slideshow, btn_rotate…: same keys as the toggles
 * it replaces), sent to Admin Next with a `change` event.
 *
 * Blueprint: no `label` (the name is on the button, so Admin Next draws no
 * label column), `text` = name, `placeholder` = tooltip (the api plugin
 * only passes known field properties on, translated; Admin Next does
 * nothing with a custom field's placeholder). The buttons of a section
 * line up in a row: each tags its row (data-galinf-btn-row) and one
 * stylesheet, added to the document once, sets tagged rows inline. If
 * Admin Next's markup changes, nothing is tagged and the buttons simply
 * stack, one per line.
 */
const TAG = window.__GRAV_FIELD_TAG;

const I18N = () => window.__GRAV_I18N;
// Blueprint texts are keys (PLUGIN_GALINF.*), translated here.
const tr = (s) => {
    if (typeof s !== 'string' || s === '') return '';
    return /^PLUGIN_[A-Z0-9_]+\.[A-Z0-9_.]+$/.test(s) && I18N() ? I18N().t(s) : s;
};

// Same paths as the lightbox's buttons (assets/galinf-lightbox.js).
const ICONS = {
    btn_slideshow: 'M8 5.14v13.72L19 12z',
    btn_rotate: 'M12 5V2L7.5 6 12 10V7a5 5 0 1 1-5 5H5a7 7 0 1 0 7-7z',
    btn_download: 'M12 15.6 6.8 10.4l1.4-1.4 2.8 2.8V3h2v8.8l2.8-2.8 1.4 1.4zM5 19v-4H3v4a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-4h-2v4z',
    btn_fullscreen: 'M5 5h5v2H7v3H5zm9 0h5v5h-2V7h-3zM5 14h2v3h3v2H5zm12 0h2v5h-5v-2h3z',
    btn_strip: 'M2 8h5v8H2zm7 0h6v8H9zm8 0h5v8h-5z',
    btn_info: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 2a8 8 0 1 1 0 16 8 8 0 0 1 0-16zm-1 3h2v2h-2zm0 4h2v6h-2z',
};

const ROW_CSS = `
[data-galinf-btn-row] { display: inline-block; vertical-align: top; margin-right: .6rem; }
`;
let sheetAdded = false;
const addSheet = () => {
    if (sheetAdded) return;
    sheetAdded = true;
    const sheet = new CSSStyleSheet();
    sheet.replaceSync(ROW_CSS);
    document.adoptedStyleSheets = [...document.adoptedStyleSheets, sheet];
};

const isOn = (v) => v === true || v === 1 || v === '1' || v === 'true';

class GalinfLightboxButtonField extends HTMLElement {
    constructor() {
        super();
        this._field = null;
        this._value = false;
        this.attachShadow({ mode: 'open' });
    }

    set field(v) { this._field = v; this._render(); }
    get field() { return this._field; }
    set value(v) { this._value = isOn(v); this._render(); }
    get value() { return this._value; }

    connectedCallback() {
        addSheet();
        let row = this;
        while (row.parentElement && !row.parentElement.classList.contains('space-y-5')) row = row.parentElement;
        if (row.parentElement) {
            this._row = row;
            row.setAttribute('data-galinf-btn-row', '');
        }
        this._render();
        // Admin language changed without a reload: render again.
        this._unsubLocale = I18N()?.subscribe?.(() => this._render());
    }

    disconnectedCallback() {
        this._row?.removeAttribute('data-galinf-btn-row');
        this._row = null;
        this._unsubLocale?.();
    }

    _toggle() {
        this._value = !this._value;
        this._render();
        this.dispatchEvent(new CustomEvent('change', { detail: this._value }));
    }

    _render() {
        if (!this.shadowRoot) return;
        const f = this._field || {};
        const name = tr(f.text) || f.name || '';
        const tip = tr(f.placeholder) || name;
        const path = ICONS[String(f.name || '').split('.').pop()] || '';
        this.shadowRoot.innerHTML = `
            <style>
                :host { display: inline-block; }
                button {
                    display: inline-flex; align-items: center; gap: .5rem;
                    height: 2.5rem; padding: 0 .9rem; border-radius: .5rem;
                    border: 1px solid var(--border); background: transparent;
                    color: color-mix(in oklab, var(--foreground) 55%, transparent);
                    font: inherit; font-size: .875rem; font-weight: 500; cursor: pointer;
                    transition: background-color .15s, color .15s, border-color .15s;
                }
                button:hover { border-color: color-mix(in oklab, var(--foreground) 35%, transparent); }
                button[aria-pressed="true"] {
                    background: var(--primary); border-color: var(--primary);
                    color: var(--primary-foreground);
                }
                button[aria-pressed="false"] svg { opacity: .6; }
                button:focus-visible { outline: 2px solid var(--ring); outline-offset: 2px; }
                svg { width: 20px; height: 20px; fill: currentColor; flex: none; }
            </style>
            <button type="button" aria-pressed="${this._value}" title="${this._esc(tip)}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="${path}"/></svg>${this._esc(name)}
            </button>`;
        this.shadowRoot.querySelector('button').addEventListener('click', () => this._toggle());
    }

    _esc(s) {
        return String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }
}

customElements.define(TAG, GalinfLightboxButtonField);
