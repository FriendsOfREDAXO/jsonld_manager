/**
 * JSON-LD Manager: shared behaviour of the backend pages.
 *
 * The content security policy of the backend blocks inline event handlers, so the markup only carries data attributes:
 *   data-jsonld-confirm="text"   asks before a button, link or form does its work
 *   data-jsonld-call="name"      calls the function `name` of the page
 *   data-jsonld-href="url"       makes a table row open a url (not for clicks on controls in it)
 *   data-jsonld-rows             list with rows to add and remove
 */
(() => {
    'use strict';

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const confirmed = target.closest('[data-jsonld-confirm]:not(form)');
        if (confirmed && !window.confirm(confirmed.dataset.jsonldConfirm)) {
            event.preventDefault();
            return;
        }

        const caller = target.closest('[data-jsonld-call]');
        if (caller && !caller.matches('select, input[type="checkbox"]') && typeof window[caller.dataset.jsonldCall] === 'function') {
            window[caller.dataset.jsonldCall](caller);
            return;
        }

        const add = target.closest('[data-jsonld-row-add]');
        if (add) {
            const list = add.closest('[data-jsonld-rows]');
            const index = Number(list.dataset.jsonldNext || 0);
            list.dataset.jsonldNext = String(index + 1);
            list.querySelector('tbody').insertAdjacentHTML('beforeend', list.querySelector('template').innerHTML.replaceAll('__i__', String(index)));
            list.querySelector('tbody tr:last-child input')?.focus();
            list.dispatchEvent(new Event('change', { bubbles: true }));
            return;
        }

        const remove = target.closest('[data-jsonld-row-remove]');
        if (remove) {
            const list = remove.closest('[data-jsonld-rows]');
            remove.closest('tr').remove();
            list.querySelector('[data-jsonld-row-add]').focus();
            list.dispatchEvent(new Event('change', { bubbles: true }));
            return;
        }

        const row = target.closest('[data-jsonld-href]');
        if (row && !target.closest('a, button, input, label, select, textarea')) {
            window.location.href = row.dataset.jsonldHref;
        }
    });

    document.addEventListener('change', (event) => {
        const caller = event.target instanceof Element ? event.target.closest('select[data-jsonld-call], input[type="checkbox"][data-jsonld-call]') : null;
        if (caller && typeof window[caller.dataset.jsonldCall] === 'function') {
            window[caller.dataset.jsonldCall](caller);
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (form instanceof HTMLFormElement && form.dataset.jsonldConfirm && !window.confirm(form.dataset.jsonldConfirm)) {
            event.preventDefault();
        }
    });
})();
