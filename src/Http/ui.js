'use strict';

(() => {
    document.documentElement.classList.add('js');
    const region = document.querySelector('.toast-region') || document.body.appendChild(document.createElement('div'));
    region.className = 'toast-region';
    region.setAttribute('aria-live', 'polite');
    const text = document.body.dataset;
    let toastTimer;
    function dismissible(element) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'toast-dismiss';
        button.setAttribute('aria-label', text.dismissNotice);
        button.appendChild(document.getElementById('icon-close-template').content.cloneNode(true));
        button.addEventListener('click', () => element.remove());
        element.appendChild(button);
    }
    function toast(message, type = 'success') {
        clearTimeout(toastTimer);
        const dialog = document.querySelector('dialog.modal[open]');
        (dialog || document.body).appendChild(region);
        const element = document.createElement('div');
        element.className = `toast toast-${type}`;
        element.setAttribute('role', type === 'error' ? 'alert' : 'status');
        element.textContent = message;
        dismissible(element);
        region.replaceChildren(element);
        if (type !== 'error') toastTimer = setTimeout(() => element.remove(), 6000);
    }
    const initialToast = region.querySelector('.toast');
    if (initialToast) {
        dismissible(initialToast);
        if (!initialToast.classList.contains('toast-error')) toastTimer = setTimeout(() => initialToast.remove(), 6000);
    }
    document.querySelectorAll('[data-dismiss-alert]').forEach(button => {
        button.addEventListener('click', () => button.closest('[data-alert]').remove());
    });
    document.querySelectorAll('[data-dashboard-editor]').forEach(form => {
        const list = form.querySelector('[data-dashboard-list]');
        const add = form.querySelector('[data-dashboard-add]');
        let next = list.children.length;
        const update = () => {
            list.querySelectorAll('[data-dashboard-row]').forEach((row, index) => {
                row.querySelectorAll('[name]').forEach(field => {
                    field.name = field.name.replace(/widgets\[\d+\]/, `widgets[${index}]`);
                });
            });
            add.disabled = list.children.length >= 24;
        };
        add.addEventListener('click', () => {
            if (list.children.length >= 24) return;
            const type = form.querySelector('[data-dashboard-type]').value;
            const template = [...form.querySelectorAll('template[data-dashboard-template]')].find(item => item.dataset.dashboardTemplate === type);
            if (!template) return;
            const row = template.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[name]').forEach(field => { field.name = field.name.replace('__INDEX__', String(next)); });
            next += 1;
            list.appendChild(row);
            row.querySelector('input[type="checkbox"]').focus();
            update();
        });
        list.addEventListener('click', event => {
            const button = event.target.closest('[data-dashboard-up], [data-dashboard-down], [data-dashboard-remove]');
            if (!button) return;
            const row = button.closest('[data-dashboard-row]');
            if (button.hasAttribute('data-dashboard-remove')) {
                row.remove();
                add.focus();
                update();
                return;
            } else if (button.hasAttribute('data-dashboard-up') && row.previousElementSibling) {
                list.insertBefore(row, row.previousElementSibling);
            } else if (button.hasAttribute('data-dashboard-down') && row.nextElementSibling) {
                list.insertBefore(row.nextElementSibling, row);
            }
            update();
            button.focus();
        });
        update();
    });
    document.addEventListener('change', event => {
        const input = event.target;
        if (!input.matches('[data-file-dropzone] input[type="file"]')) return;
        const selection = input.closest('form').querySelector('[data-file-selection]');
        selection.hidden = !input.files.length;
        selection.querySelector('[data-file-name]').textContent = input.files[0]?.name || '';
    });
    document.addEventListener('click', event => {
        const clear = event.target.closest('[data-file-clear]');
        if (!clear) return;
        const input = clear.closest('form').querySelector('[data-file-dropzone] input[type="file"]');
        input.value = '';
        input.dispatchEvent(new Event('change', { bubbles: true }));
        input.focus();
    });
    document.addEventListener('dragover', event => {
        const dropzone = event.target.closest('[data-file-dropzone]');
        if (!dropzone) return;
        event.preventDefault();
        dropzone.classList.add('is-dragging');
    });
    document.addEventListener('dragleave', event => {
        const dropzone = event.target.closest('[data-file-dropzone]');
        if (dropzone && !dropzone.contains(event.relatedTarget)) dropzone.classList.remove('is-dragging');
    });
    document.addEventListener('drop', event => {
        const dropzone = event.target.closest('[data-file-dropzone]');
        if (!dropzone) return;
        event.preventDefault();
        dropzone.classList.remove('is-dragging');
        const input = dropzone.querySelector('input[type="file"]');
        if (input.disabled) return;
        if (event.dataTransfer.files.length !== 1) {
            toast(text.uploadOneFile, 'error');
            return;
        }
        input.files = event.dataTransfer.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    });
    document.querySelectorAll('form[data-auto-submit]').forEach(form => {
        let timer;
        const submit = () => {
            const start = form.querySelector('[name="start"]');
            const end = form.querySelector('[name="end"]');
            if (start && end && !start.disabled && !end.disabled && (!start.value || !end.value || !start.validity.valid || !end.validity.valid || start.value > end.value)) return;
            if (form.checkValidity()) form.requestSubmit();
        };
        form.querySelectorAll('select, input[data-ui-date], input[name="year_choice"]').forEach(field => {
            field.addEventListener('change', () => {
                if (form.matches('[data-activity-filters]') && field.name === 'period') {
                    form.querySelectorAll('[name="year_choice"], [name="month_choice"], [name="start"], [name="end"]').forEach(input => { input.disabled = true; });
                    submit();
                } else if (form.matches('[data-report-filters]') && field.matches('input[data-ui-date]')) {
                    form.classList.add('is-dirty');
                } else {
                    submit();
                }
            });
        });
        form.querySelectorAll('input[type="search"]').forEach(field => {
            field.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(submit, 600); });
            field.addEventListener('search', () => { clearTimeout(timer); submit(); });
        });
        document.addEventListener('click', event => {
            if (event.target.closest('[data-print]')) window.print();
        });
    });
    document.querySelectorAll('[data-activity-feed]').forEach(feed => {
        if (!('IntersectionObserver' in window)) return;
        let loading = false;
        const observer = new IntersectionObserver(async entries => {
            const link = entries.find(entry => entry.isIntersecting)?.target;
            if (!link || loading) return;
            loading = true;
            observer.unobserve(link);
            try {
                const response = await fetch(link.href, { credentials: 'same-origin' });
                if (!response.ok) throw new Error('Activity request failed');
                const document = new DOMParser().parseFromString(await response.text(), 'text/html');
                const batch = document.querySelector('[data-activity-batch]');
                const navigation = batch?.querySelector('[data-activity-navigation]');
                const previous = link.closest('[data-activity-batch]');
                if (!batch || !navigation || !previous) throw new Error('Activity response is invalid');
                if (batch.dataset.month === previous.dataset.month) {
                    const target = previous.querySelector('tbody');
                    const rows = batch.querySelector('tbody');
                    if (!target || !rows) throw new Error('Activity response is invalid');
                    target.append(...rows.children);
                    link.closest('[data-activity-navigation]').replaceWith(navigation);
                } else {
                    link.closest('[data-activity-navigation]').remove();
                    feed.appendChild(batch);
                }
            } catch (error) {
                link.insertAdjacentText('afterend', ` ${feed.dataset.loadError}`);
            } finally {
                loading = false;
                const next = feed.querySelector('[data-activity-next]');
                if (next && next !== link) observer.observe(next);
            }
        }, { rootMargin: '200px' });
        const next = feed.querySelector('[data-activity-next]');
        if (next) observer.observe(next);
    });
    document.querySelectorAll('.more-tools, .action-menu').forEach(menu => {
        document.addEventListener('click', event => {
            if (!menu.contains(event.target)) menu.open = false;
        });
        menu.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                menu.open = false;
                menu.querySelector('summary').focus();
            }
        });
    });

    document.addEventListener('click', event => {
        const row = event.target.closest('tr[data-transaction-row]');
        if (row && !event.target.closest('a, button, input, select, textarea')) {
            row.querySelector('a[data-transaction-url]')?.click();
        }
    });
    document.querySelectorAll('[data-open-dialog]').forEach(button => {
        button.addEventListener('click', event => {
            if (event.defaultPrevented || (button.matches('a[href]') && (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey))) return;
            const dialog = document.getElementById(button.dataset.openDialog);
            if (!dialog) return;
            event.preventDefault();
            const menu = button.closest('.action-menu');
            if (menu) menu.open = false;
            if (!dialog.open) dialog.showModal();
        });
    });
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-close-dialog]');
        if (button) button.closest('dialog')?.close();
    });
    document.querySelectorAll('dialog.modal').forEach(dialog => {
        dialog.addEventListener('close', () => {
            if (dialog.contains(region)) document.body.appendChild(region);
        });
        dialog.addEventListener('click', event => {
            if (event.target !== dialog) return;
            const rect = dialog.getBoundingClientRect();
            if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
        });
        dialog.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                dialog.close();
            }
        });
    });
    const conversionDialog = document.getElementById('convert-structure');
    if (conversionDialog) {
        conversionDialog.querySelectorAll('[name="conversion_choice"]').forEach(choice => {
            choice.addEventListener('change', () => {
                conversionDialog.querySelectorAll('[data-conversion-form]').forEach(form => {
                    form.hidden = form.dataset.conversionForm !== choice.value;
                });
            });
            const form = conversionDialog.querySelector('[data-conversion-form="fund_to_account"]');
            const source = form.elements.source;
            const name = form.elements.name;
            const type = form.elements.account_type;
            const summary = form.querySelector('[data-conversion-summary]');
            let suggestedName = '';
            function updateConversionSummary() {
                const option = source.selectedOptions[0];
                summary.hidden = !source.value;
                if (!source.value) {
                    summary.textContent = '';
                    return;
                }
                const values = { balance: option.dataset.balance, fund: option.dataset.name, type: type.selectedOptions[0].textContent };
                summary.textContent = summary.dataset.template.replace(/\{(balance|fund|type)\}/g, (_, key) => values[key]);
            }
            source.addEventListener('change', () => {
                const nextName = source.selectedOptions[0].dataset.name || '';
                if (!name.value || name.value === suggestedName) {
                    name.value = nextName;
                    name.dispatchEvent(new Event('input', { bubbles: true }));
                }
                suggestedName = nextName;
                updateConversionSummary();
            });
            type.addEventListener('change', updateConversionSummary);
        });
    }
    const transactionDialog = document.getElementById('transaction-dialog');
    if (transactionDialog) {
        const panel = transactionDialog.querySelector('[data-transaction-panel]');
        const submitting = new WeakSet();
        let detailUrl = '';
        let generation = 0;
        const fetchOptions = { credentials: 'same-origin', headers: { 'X-OpenAccounts-Fetch': '1' } };
        async function loadDetail() {
            const current = ++generation;
            panel.textContent = text.transactionLoading;
            const response = await fetch(detailUrl, fetchOptions);
            if (!response.ok || response.redirected) throw new Error(text.transactionLoadError);
            const html = await response.text();
            if (current !== generation || !transactionDialog.open) return;
            const fragment = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-transaction-detail]');
            if (!fragment) throw new Error(text.transactionLoadError);
            panel.replaceChildren(fragment);
            const undo = fragment.querySelector('.undo-action');
            const confirmation = undo?.querySelector('[data-undo-confirmation]');
            if (undo && confirmation) {
                confirmation.id = 'transaction-undo-confirmation';
                confirmation.hidden = !undo.open;
                undo.querySelector('summary').setAttribute('aria-controls', confirmation.id);
                fragment.querySelector('.transaction-detail-body').append(confirmation);
                undo.addEventListener('toggle', () => {
                    confirmation.hidden = !undo.open;
                    if (undo.open) confirmation.scrollIntoView({ block: 'nearest' });
                });
            }
            transactionDialog.querySelector('[data-close-dialog]').focus();
        }
        transactionDialog.addEventListener('close', () => { generation++; });
        document.addEventListener('click', async event => {
            const link = event.target.closest('a[data-transaction-url]');
            if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            detailUrl = link.dataset.transactionUrl;
            if (!transactionDialog.open) transactionDialog.showModal();
            try { await loadDetail(); } catch (error) { panel.textContent = error.message; }
        });
        panel.addEventListener('click', async event => {
            const link = event.target.closest('[data-transaction-correction]');
            if (!link) return;
            event.preventDefault();
            const current = ++generation;
            try {
                const response = await fetch(link.href, fetchOptions);
                if (!response.ok || response.redirected) throw new Error(text.transactionLoadError);
                const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
                if (current !== generation || !transactionDialog.open) return;
                const form = parsed.querySelector('[data-correction-form]');
                if (!form) throw new Error(text.transactionLoadError);
                const heading = document.createElement('h3');
                heading.textContent = link.textContent;
                panel.replaceChildren(heading, form);
                form.querySelector('input:not([type="hidden"]), select, textarea, button')?.focus();
            } catch (error) { toast(error.message, 'error'); }
        });
        panel.addEventListener('change', event => {
            const input = event.target;
            if (input.matches('[data-receipt-upload] input[type="file"]') && input.files.length) input.form.requestSubmit();
        });
        panel.addEventListener('submit', async event => {
            const form = event.target;
            if (!form.matches('[data-transaction-action], [data-correction-form]')) return;
            event.preventDefault();
            if (submitting.has(form)) return;
            submitting.add(form);
            const button = event.submitter;
            const file = form.matches('[data-receipt-upload]') ? form.querySelector('input[type="file"]') : null;
            const status = form.querySelector('[data-upload-status]');
            const submittedUrl = detailUrl;
            const submittedGeneration = generation;
            const data = new FormData(form);
            if (button) button.disabled = true;
            if (file) {
                file.disabled = true;
                form.setAttribute('aria-busy', 'true');
                status.textContent = form.dataset.uploading;
            }
            try {
                const response = await fetch(form.getAttribute('action') || location.href, { ...fetchOptions, method: 'POST', body: data });
                if (!response.ok) {
                    const contentType = response.headers.get('content-type') || '';
                    const message = contentType.includes('application/json') ? (await response.json()).error : (contentType.includes('text/plain') ? await response.text() : text.saveUnconfirmed);
                    throw new Error(message || text.saveUnconfirmed);
                }
                if (form.matches('[data-correction-form]')) {
                    if (!response.redirected) throw new Error(text.saveUnconfirmed);
                    if (transactionDialog.open && submittedGeneration === generation && submittedUrl === detailUrl) transactionDialog.close();
                    toast(text.correctionSent);
                } else {
                    const result = await response.json();
                    if (transactionDialog.open && submittedGeneration === generation && submittedUrl === detailUrl) await loadDetail();
                    toast(result.message);
                }
            } catch (error) {
                if (file) file.value = '';
                toast(error.message, 'error');
            } finally {
                submitting.delete(form);
                if (button) button.disabled = false;
                if (file) {
                    file.disabled = false;
                    form.removeAttribute('aria-busy');
                    status.textContent = '';
                }
            }
        });
    }
    const url = new URL(location.href);
    const requestedMoneyAction = url.searchParams.get('open');
    if (['in', 'out', 'transfer', 'add_account', 'add_fund'].includes(requestedMoneyAction)) {
        const button = document.querySelector(`[data-open-dialog="money-${requestedMoneyAction}"]`);
        url.searchParams.delete('open');
        history.replaceState(null, '', url.href);
        if (button && !button.disabled) button.click();
    }

    document.querySelectorAll('[data-journal-form]').forEach(form => {
        const lines = form.querySelector('[data-journal-lines]');
        const template = form.querySelector('[data-journal-template]');
        const add = form.querySelector('[data-add-line]');
        const post = form.querySelector('[data-post-entry]');
        const separator = form.dataset.decimalSeparator;
        const digits = Number(form.dataset.baseDigits);
        const currency = form.dataset.baseCurrency;
        let nextIndex = lines.querySelectorAll('[data-journal-row]').length;
        function parse(value, maxScale) {
            const parts = value.trim().split(separator);
            if (parts.length > 2 || !/^\d{1,16}$/.test(parts[0]) || (parts.length === 2 && (!/^\d+$/.test(parts[1]) || parts[1].length > maxScale))) return null;
            const scale = parts.length === 2 ? parts[1].length : 0;
            return { value: BigInt(parts.join('')), scale };
        }
        function format(value) {
            const raw = value.toString().padStart(digits + 1, '0');
            return `${form.dataset.currencySymbol}${digits ? raw.slice(0, -digits) + separator + raw.slice(-digits) : raw}`;
        }
        function update() {
            let debits = 0n;
            let credits = 0n;
            let count = 0;
            let valid = true;
            const rows = Array.from(lines.querySelectorAll('[data-journal-row]'));
            rows.forEach(row => {
                row.querySelector('[data-remove-line]').disabled = rows.length <= 2;
                const account = row.querySelector('[name$="[account]"]').value;
                const rawAmount = row.querySelector('[name$="[amount]"]').value.trim();
                if (!account && !rawAmount) return;
                const amount = parse(rawAmount, 8);
                const rate = parse(row.querySelector('[name$="[rate]"]').value, 12);
                const lineCurrency = row.querySelector('[name$="[currency]"]').value;
                if (!account || !amount || !rate || amount.value <= 0n || rate.value <= 0n || !/^[A-Z]{3}$/.test(lineCurrency)
                    || (lineCurrency === currency && rate.value !== 10n ** BigInt(rate.scale))) {
                    valid = false;
                    return;
                }
                const denominator = 10n ** BigInt(amount.scale + rate.scale);
                const numerator = amount.value * rate.value * 10n ** BigInt(digits);
                const converted = (numerator * 2n + denominator) / (denominator * 2n);
                if (row.querySelector('[name$="[side]"]').value === 'debit') debits += converted;
                else credits += converted;
                count++;
            });
            form.querySelector('[data-total-debits]').textContent = format(debits);
            form.querySelector('[data-total-credits]').textContent = format(credits);
            form.querySelector('[data-total-difference]').textContent = format(debits >= credits ? debits - credits : credits - debits);
            post.disabled = !valid || count < 2 || debits !== credits;
            add.disabled = rows.length >= 100;
        }
        add.addEventListener('click', () => {
            const fragment = template.content.cloneNode(true);
            fragment.querySelectorAll('[name]').forEach(field => { field.name = field.name.replace('__INDEX__', nextIndex); });
            nextIndex++;
            lines.appendChild(fragment);
            update();
            lines.lastElementChild.querySelector('select').focus();
        });
        lines.addEventListener('click', event => {
            const button = event.target.closest('[data-remove-line]');
            if (button && lines.querySelectorAll('[data-journal-row]').length > 2) {
                button.closest('[data-journal-row]').remove();
                update();
            }
        });
        form.addEventListener('input', update);
        form.addEventListener('change', update);
        update();
    });

    const newKey = () => Array.from(crypto.getRandomValues(new Uint8Array(32)), byte => byte.toString(16).padStart(2, '0')).join('');
    async function directRequest(form, data) {
        let failure;
        let uncertain = false;
        for (let attempt = 0; attempt < 2; attempt++) {
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), form.hasAttribute('data-spreadsheet-import') ? 120000 : 15000);
            try {
                const response = await fetch(form.getAttribute('action') || location.href, {
                    method: 'POST', body: data, credentials: 'same-origin', signal: controller.signal,
                    headers: { 'X-OpenAccounts-Fetch': '1', 'X-OpenAccounts-Direct': '1' },
                });
                if (response.ok && response.headers.get('content-type')?.includes('application/json')) {
                    const result = await response.json();
                    if (typeof result.location === 'string') return result;
                }
                const result = response.status === 400 && response.headers.get('content-type')?.includes('application/json') ? await response.json() : null;
                failure = new Error(result?.error || (response.status === 403 ? text.permissionDenied : text.saveUnconfirmed));
                failure.field = result?.field;
                failure.validation = [400, 403].includes(response.status) && !uncertain;
                if (![400, 403].includes(response.status)) uncertain = true;
            } catch (error) {
                failure = new Error(text.saveUnconfirmed);
                uncertain = true;
            } finally {
                clearTimeout(timer);
            }
            if (attempt === 0) await new Promise(resolve => setTimeout(resolve, 300));
        }
        throw failure;
    }

    document.querySelectorAll('[data-segmented-tabs]').forEach(tabs => {
        const buttons = Array.from(tabs.querySelectorAll('[role="tab"]'));
        function activate(button) {
            if (button.disabled) return;
            buttons.forEach(tab => {
                const active = tab === button;
                tab.setAttribute('aria-selected', String(active));
                tab.tabIndex = active ? 0 : -1;
                const panel = document.getElementById(tab.dataset.segmentTarget);
                if (panel) panel.hidden = !active;
            });
        }
        tabs.addEventListener('click', event => {
            const button = event.target.closest('[role="tab"]');
            if (button && tabs.contains(button)) activate(button);
        });
        tabs.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            const enabled = buttons.filter(button => !button.disabled);
            if (!enabled.length) return;
            const index = enabled.indexOf(document.activeElement);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? enabled.length - 1
                : (index + (event.key === 'ArrowRight' ? 1 : -1) + enabled.length) % enabled.length;
            event.preventDefault();
            activate(enabled[next]);
            enabled[next].focus();
        });
    });
    document.querySelectorAll('[data-distinct-pair]').forEach(group => {
        const [from, to] = group.querySelectorAll('[data-pair-select]');
        function update(changed) {
            const source = from.selectedOptions[0];
            const destination = to.selectedOptions[0];
            if (changed === from && to.value && (to.value === from.value
                || (group.hasAttribute('data-same-account') && destination.dataset.account !== source.dataset.account))) to.value = '';
            Array.from(from.options).forEach(option => { if (option.value) option.disabled = option.value === to.value; });
            Array.from(to.options).forEach(option => {
                if (!option.value) return;
                option.disabled = option.value === from.value;
                option.hidden = group.hasAttribute('data-same-account') && !!from.value && option.dataset.account !== source.dataset.account;
            });
            [from, to].forEach(select => {
                const balance = select.closest('label').querySelector('[data-selection-balance]');
                const value = select.selectedOptions[0]?.dataset.balance;
                balance.textContent = value ? `${balance.dataset.prefix}: ${value}` : '';
            });
        }
        from.addEventListener('change', () => update(from));
        to.addEventListener('change', () => update(to));
        update();
    });
    document.querySelectorAll('select[data-fund-account]').forEach(select => {
        const account = select.form.elements[select.dataset.fundAccount];
        function updateOptions() {
            Array.from(select.options).forEach(option => {
                if (option.value) option.hidden = !account.value || option.dataset.account !== account.value;
            });
            if (select.selectedOptions[0]?.hidden) select.value = '';
            const available = Array.from(select.options).filter(option => option.value && !option.hidden && !option.disabled);
            if (select.hasAttribute('data-auto-default') && !select.value && available.length === 1) select.value = available[0].value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
        account.addEventListener('change', updateOptions);
        updateOptions();
    });
    document.querySelectorAll('select[data-auto-default]:not([data-fund-account])').forEach(select => {
        const available = Array.from(select.options).filter(option => option.value && !option.disabled && !option.hidden);
        if (!select.value && available.length === 1) select.value = available[0].value;
    });
    document.querySelectorAll('[data-money-entry]').forEach(form => {
        const fund = form.querySelector('select[name="fund"]');
        const balance = form.querySelector('[data-fund-balance]');
        if (!fund || !balance) return;
        function updateBalance() {
            const value = fund.selectedOptions[0]?.dataset.balance;
            balance.textContent = value ? `${balance.dataset.prefix}: ${value}` : '';
        }
        fund.addEventListener('change', updateBalance);
        updateBalance();
    });

    document.querySelectorAll('[data-import-transfer]').forEach(section => {
        const direction = section.querySelector('[data-import-transfer-direction]');
        const label = section.querySelector('[data-import-transfer-fund-label]');
        function updateLabel() {
            label.textContent = direction.value === 'in' ? label.dataset.sourceLabel
                : direction.value === 'out' ? label.dataset.destinationLabel : label.dataset.otherLabel;
        }
        direction.addEventListener('change', updateLabel);
        updateLabel();
    });

    document.querySelectorAll('[data-bulk-form]').forEach(form => {
        const body = form.querySelector('[data-bulk-rows]');
        const template = form.querySelector('[data-bulk-template]');
        const add = form.querySelector('[data-bulk-add]');
        function sync() {
            const rows = [];
            body.querySelectorAll('tr').forEach((row, index) => {
                const values = {};
                row.querySelectorAll('[data-bulk-field]').forEach(field => {
                    field.name = `bulk-${index}-${field.dataset.bulkField}`;
                    values[field.dataset.bulkField] = field.value;
                });
                const category = row.querySelector('[data-bulk-field="other"]').selectedOptions[0]?.dataset.category;
                values.kind = category === 'income' ? 'in' : category === 'expense' ? 'out' : '';
                rows.push(values);
                row.querySelector('[data-bulk-number]').textContent = String(index + 1);
            });
            form.elements.entries.value = JSON.stringify(rows);
            add.disabled = body.rows.length >= 100;
        }
        function addRow() {
            const row = template.content.cloneNode(true).querySelector('tr');
            const account = row.querySelector('[data-bulk-field="account"]');
            const fund = row.querySelector('[data-bulk-field="fund"]');
            account.addEventListener('change', () => {
                Array.from(fund.options).forEach(option => { if (option.value) option.hidden = option.dataset.account !== account.value; });
                if (fund.selectedOptions[0]?.hidden) fund.value = '';
            });
            row.querySelector('[data-bulk-remove]').addEventListener('click', () => {
                row.remove();
                if (!body.rows.length) addRow();
                sync();
                form.dispatchEvent(new Event('input', { bubbles: true }));
            });
            body.appendChild(row);
            sync();
        }
        form.addEventListener('input', sync);
        form.addEventListener('change', sync);
        add.addEventListener('click', () => { if (body.rows.length < 100) addRow(); });
        body.addEventListener('keydown', event => {
            if (event.key !== 'Enter' || !event.target.matches('[data-bulk-field]')) return;
            event.preventDefault();
            event.stopPropagation();
            const controls = Array.from(body.querySelectorAll('[data-bulk-field]'));
            const next = controls[controls.indexOf(event.target) + 1];
            if (next) next.focus();
            else event.target.blur();
        });
        addRow();
    });

    document.querySelectorAll('form[data-direct-save], form[data-direct-submit], form[data-apply-target]').forEach((form, formIndex) => {
        const auto = form.matches('[data-direct-save], [data-apply-target]');
        const reload = form.hasAttribute('data-direct-save') || form.hasAttribute('data-direct-submit')
            || ['experience', 'modules'].includes(form.dataset.applyTarget);
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.textContent = text.retrySave;
        retry.hidden = true;
        form.appendChild(retry);
        const editable = () => Array.from(form.elements).filter(field => field.name && !['hidden', 'submit', 'button', 'reset'].includes(field.type));
        const snapshot = () => JSON.stringify(editable().map(field => [field.name, field.value, field.checked]));
        function ready() {
            if (!editable().every(field => field.validity.valid)) return false;
            if (form.hasAttribute('data-bulk-form')) {
                return Array.from(form.querySelectorAll('[data-bulk-rows] tr')).every(row =>
                    Array.from(row.querySelectorAll('[data-bulk-field]')).every(field => field.value.trim() !== ''));
            }
            if (!form.hasAttribute('data-invoice-form')) return true;
            let complete = 0;
            for (const row of form.querySelectorAll('tbody tr')) {
                const fields = Array.from(row.querySelectorAll('input, select'));
                const filled = fields.filter(field => field.value.trim() !== '').length;
                if (filled && filled !== fields.length) return false;
                if (filled) complete++;
            }
            return complete > 0;
        }
        let saved = snapshot();
        let dirty = false;
        let busy = false;
        let finished = false;
        let failed = null;
        function clearError(field) {
            field.removeAttribute('aria-invalid');
            const error = field.nextElementSibling;
            if (error?.classList.contains('field-error') && error.dataset.directValidation === '1') {
                const descriptions = (field.getAttribute('aria-describedby') || '').split(' ').filter(id => id && id !== error.id);
                if (descriptions.length) field.setAttribute('aria-describedby', descriptions.join(' '));
                else field.removeAttribute('aria-describedby');
                error.remove();
            }
        }
        function showError(field, message) {
            clearError(field);
            field.setAttribute('aria-invalid', 'true');
            const error = document.createElement('span');
            error.id = `direct-validation-${formIndex}-${Array.from(form.elements).indexOf(field)}`;
            error.className = 'field-error';
            error.dataset.directValidation = '1';
            error.textContent = message;
            field.insertAdjacentElement('afterend', error);
            field.setAttribute('aria-describedby', [field.getAttribute('aria-describedby'), error.id].filter(Boolean).join(' '));
        }
        function lock(locked) {
            const fields = Array.from(form.querySelectorAll('input, select, textarea, button'));
            if (form.hasAttribute('data-conversion-form')) {
                fields.push(...form.closest('dialog').querySelectorAll('[name="conversion_choice"]'));
            }
            fields.forEach(field => {
                if (field === retry || field.type === 'hidden') return;
                if (locked && !Object.hasOwn(field.dataset, 'wasDisabled')) { field.dataset.wasDisabled = field.disabled ? '1' : '0'; field.disabled = true; }
                else if (!locked && Object.hasOwn(field.dataset, 'wasDisabled')) { field.disabled = field.dataset.wasDisabled === '1'; delete field.dataset.wasDisabled; }
            });
            retry.hidden = !locked;
        }
        async function save(submitter = null) {
            if (busy) return;
            if (!failed && !form.checkValidity()) return;
            const operation = failed || (() => {
                const data = submitter ? new FormData(form, submitter) : new FormData(form);
                const another = form.hasAttribute('data-money-entry') && submitter?.value === 'another';
                data.set('_direct_key', newKey());
                if (data.has('request_key')) data.set('request_key', newKey());
                if (reload && !another) data.set('_direct_reload', '1');
                return { data, snapshot: snapshot(), another };
            })();
            busy = true;
            lock(true);
            retry.disabled = true;
            try {
                const result = await directRequest(form, operation.data);
                failed = null;
                saved = operation.snapshot;
                dirty = snapshot() !== saved;
                if (operation.another) {
                    const globalDialog = form.closest('[data-global-record]');
                    if (globalDialog) {
                        if (!globalDialog.open) {
                            finished = true;
                            location.reload();
                            return;
                        }
                        globalDialog.dataset.refreshOnClose = '1';
                    }
                    form.reset();
                    form.querySelector('[data-file-selection]').hidden = true;
                    form.elements.account.dispatchEvent(new Event('change', { bubbles: true }));
                    saved = snapshot();
                    dirty = false;
                    try {
                        const response = await fetch(result.location, { credentials: 'same-origin' });
                        if (!response.ok || response.redirected) throw new Error(text.balanceRefreshError);
                        const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
                        const replacement = parsed.querySelector(`#money-${form.elements.action.value} select[name="fund"]`);
                        const fund = form.querySelector('select[name="fund"]');
                        if (fund) {
                            if (!replacement) throw new Error(text.balanceRefreshError);
                            Array.from(fund.options).forEach(option => {
                                const current = Array.from(replacement.options).find(item => item.value === option.value);
                                option.dataset.balance = current?.dataset.balance || '';
                            });
                            fund.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                        toast(text.savedNotice);
                    } catch (error) {
                        form.querySelectorAll('select[name="fund"] option').forEach(option => { delete option.dataset.balance; });
                        form.querySelector('select[name="fund"]')?.dispatchEvent(new Event('change', { bubbles: true }));
                        toast(text.balanceRefreshError, 'error');
                    }
                    lock(false);
                    form.elements.amount.focus();
                } else if (reload) {
                    finished = true;
                    if (form.closest('[data-global-record]')) location.reload();
                    else location.assign(result.location);
                } else {
                    lock(false);
                    toast(text.savedNotice);
                }
            } catch (error) {
                if (error.validation) {
                    failed = null;
                    lock(false);
                    const field = editable().find(item => item.name === error.field);
                    if (field) showError(field, error.message);
                } else {
                    failed = operation;
                }
                toast(error.message || text.saveUnconfirmed, 'error');
            } finally {
                busy = false;
                retry.disabled = false;
            }
        }
        form.addEventListener('invalid', event => {
            event.preventDefault();
            showError(event.target, event.target.validationMessage);
            toast(text.checkHighlighted, 'error');
        }, true);
        form.addEventListener('input', event => {
            if (event.target.matches('input, select, textarea')) clearError(event.target);
            dirty = snapshot() !== saved;
        });
        form.addEventListener('change', () => { dirty = snapshot() !== saved; });
        form.addEventListener('click', event => {
            if (event.target.closest('[data-add-line], [data-remove-line]')) dirty = snapshot() !== saved;
        });
        form.addEventListener('focusout', event => {
            if (auto && editable().includes(event.target) && dirty && !busy && !failed && ready()) save();
        });
        form.addEventListener('keydown', event => {
            if (auto && event.key === 'Enter' && editable().includes(event.target) && event.target.tagName !== 'TEXTAREA') {
                event.preventDefault();
                event.target.blur();
            }
        });
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (!failed) save(event.submitter);
        });
        retry.addEventListener('click', () => { if (failed) save(); });
        if (form.hasAttribute('data-money-entry') || form.hasAttribute('data-transfer-form')) {
            form.closest('dialog')?.addEventListener('close', () => {
                if (busy || failed) return;
                if (form.closest('dialog').dataset.refreshOnClose) {
                    finished = true;
                    location.reload();
                    return;
                }
                form.reset();
                const selection = form.querySelector('[data-file-selection]');
                if (selection) selection.hidden = true;
                form.querySelectorAll('select').forEach(select => select.dispatchEvent(new Event('change', { bubbles: true })));
                saved = snapshot();
                dirty = false;
            });
        }
        window.addEventListener('beforeunload', event => {
            if (!finished && (dirty || busy || failed)) event.preventDefault();
        });
    });

})();
