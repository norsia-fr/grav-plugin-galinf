/**
 * Galinf — marker put first in each `conditional` group of the blueprint.
 *
 * Admin Next (2.2.28) lays a conditional group's fields out in one block
 * with no space between them, while the section's other rows are 1.25rem
 * apart (space-y-5). This marker tags its group's block
 * (data-galinf-group) and its own row (data-galinf-group-mark), and one
 * stylesheet, added to the document once, gives tagged blocks the usual
 * spacing, links them to the switch above (a thin line, labels set in)
 * and hides the marker's row. Groups of other plugins are left
 * alone. If Admin Next's markup changes, nothing is tagged and the group
 * simply shows as before.
 *
 * Display only: no value, it takes no part in saving the form.
 */
const TAG = window.__GRAV_FIELD_TAG;

const CSS = `
[data-galinf-group] { position: relative; display: flex; flex-direction: column; gap: 1.25rem; }
[data-galinf-group] > [data-galinf-group-mark] { display: none; }
/* Link to the switch above: a thin line under it, labels set in. */
[data-galinf-group]::before {
    content: ''; position: absolute; left: 2px; top: -14px; bottom: 2px; width: 2px;
    border-radius: 2px; background: color-mix(in oklab, var(--foreground) 28%, transparent);
}
[data-galinf-group] > .grid > :first-child { padding-left: 1.25rem; }
/* A nested group has no block: its rows follow its marker in the
   enclosing block (it must be the last thing of its group). A second
   line marks them, labels set in further. */
[data-galinf-group] > [data-galinf-group-mark="nested"] ~ .grid { position: relative; }
[data-galinf-group] > [data-galinf-group-mark="nested"] ~ .grid::before {
    content: ''; position: absolute; left: 8px; top: -14px; bottom: 2px; width: 2px;
    border-radius: 2px; background: color-mix(in oklab, var(--foreground) 28%, transparent);
}
[data-galinf-group] > [data-galinf-group-mark="nested"] ~ .grid > :first-child { padding-left: 1.875rem; }
`;

let sheetAdded = false;
const addSheet = () => {
    if (sheetAdded) return;
    sheetAdded = true;
    const sheet = new CSSStyleSheet();
    sheet.replaceSync(CSS);
    document.adoptedStyleSheets = [...document.adoptedStyleSheets, sheet];
};

class GalinfGroupField extends HTMLElement {
    set field(v) { this._field = v; }
    get field() { return this._field; }
    set value(v) { this._value = v; }   // no value
    get value() { return this._value; }

    connectedCallback() {
        addSheet();
        // The group's block: the nearest field wrapper around the marker.
        const block = this.closest('.transition-opacity');
        if (!block) return;
        let row = this;
        while (row.parentElement && row.parentElement !== block) row = row.parentElement;
        if (row.parentElement !== block) return;
        this._block = block;
        this._row = row;
        block.setAttribute('data-galinf-group', '');
        // The group's own marker comes first in the block; one further
        // down belongs to a nested group.
        row.setAttribute('data-galinf-group-mark', row === block.firstElementChild ? '' : 'nested');
    }

    disconnectedCallback() {
        // A nested group has no block of its own: Admin Next lays its
        // fields out flat in the enclosing group's block, which then holds
        // two markers. Untag the block only once none is left.
        if (this._block && !this._block.querySelector(TAG)) {
            this._block.removeAttribute('data-galinf-group');
        }
        this._row?.removeAttribute('data-galinf-group-mark');
        this._block = this._row = null;
    }
}

customElements.define(TAG, GalinfGroupField);
