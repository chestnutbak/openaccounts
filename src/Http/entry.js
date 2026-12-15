'use strict';

(() => {
    const dialog = document.getElementById('entry-record-dialog');
    const filter = form => {
        const kind = form.elements.kind.value;
        const account = form.elements.account.value;
        for (const option of form.elements.other.options) {
            if (!option.value) continue;
            option.disabled = option.dataset.entryKind !== kind;
            option.hidden = option.disabled;
        }
        for (const option of form.elements.fund.options) {
            if (!option.value) continue;
            option.disabled = option.dataset.entryAccount !== account;
            option.hidden = option.disabled;
        }
        if (form.elements.other.selectedOptions[0]?.disabled) form.elements.other.value = '';
        if (form.elements.fund.selectedOptions[0]?.disabled) form.elements.fund.value = '';
    };
    document.querySelectorAll('[data-entry-form]').forEach(form => {
        form.elements.kind.addEventListener('change', () => filter(form));
        form.elements.account.addEventListener('change', () => filter(form));
        filter(form);
    });
    document.querySelectorAll('[data-entry-open]').forEach(link => {
        link.addEventListener('click', event => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || !dialog || typeof dialog.showModal !== 'function') return;
            event.preventDefault();
            const form = dialog.querySelector('[data-entry-form]');
            form.elements.kind.value = link.dataset.entryOpen;
            filter(form);
            link.closest('details').open = false;
            if (!dialog.open) dialog.showModal();
        });
    });
    dialog?.querySelector('[data-entry-close]')?.addEventListener('click', () => dialog.close());
    const editor = document.getElementById('entry-dashboard-dialog');
    document.querySelectorAll('[data-entry-editor-open]').forEach(link => {
        link.addEventListener('click', event => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || !editor || typeof editor.showModal !== 'function') return;
            event.preventDefault();
            if (!editor.open) editor.showModal();
        });
    });
    editor?.querySelector('[data-entry-editor-close]')?.addEventListener('click', () => editor.close());
    document.querySelectorAll('[data-entry-period]').forEach(form => {
        form.addEventListener('change', () => {
            if (form.checkValidity()) form.requestSubmit();
        });
    });
    document.querySelectorAll('[data-entry-dismiss]').forEach(button => {
        const toast = button.closest('.toast');
        button.addEventListener('click', () => toast.remove());
        if (!toast.classList.contains('toast-error')) setTimeout(() => toast.remove(), 6000);
    });
    document.querySelectorAll('[data-entry-editor-list]').forEach(list => {
        const rows = () => [...list.querySelectorAll('[data-entry-widget]')];
        const reorder = (row, position) => {
            const ordered = rows();
            const index = ordered.indexOf(row);
            if (index < 0 || position < 0 || position >= ordered.length) return;
            ordered.splice(index, 1);
            ordered.splice(position, 0, row);
            ordered.forEach((item, index) => {
                list.appendChild(item);
                item.querySelector('[data-entry-rank]').value = String(index + 1);
            });
        };
        list.addEventListener('click', event => {
            const button = event.target.closest('[data-entry-move]');
            if (!button) return;
            const row = button.closest('[data-entry-widget]');
            const index = rows().indexOf(row);
            reorder(row, index + (button.dataset.entryMove === 'up' ? -1 : 1));
            button.focus();
        });
        list.addEventListener('change', event => {
            if (!event.target.matches('[data-entry-rank]')) return;
            reorder(event.target.closest('[data-entry-widget]'), Number(event.target.value) - 1);
        });
    });
})();
