(() => {
    'use strict';

    const pageSizes = [10, 25, 50, 100, 1000];

    function element(tag, className = '', text = null) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== null) node.textContent = text;
        return node;
    }

    const smallButtonClass = 'btn btn-outline-secondary btn-sm';
    const toolbarButtonClass = smallButtonClass + ' d-inline-flex align-items-center';
    const tableClass = 'table table-hover table-bordered ds-table-tight mb-0 rc-table';
    const prepBadges = {prepared: 'ds-badge-success', unprepared: 'ds-badge-danger', not_yet: 'badge-secondary'};

    function setPressed(button, pressed) {
        button.setAttribute('aria-pressed', pressed);
        button.classList.toggle('active', pressed);
    }

    function emptyResults(page) {
        const state = element('div', 'ds-empty rc-no-results');
        const icon = element('div', 'ds-empty-icon');
        const svg = page.icon('search');
        svg.setAttribute('width', '32');
        svg.setAttribute('height', '32');
        icon.append(svg);
        state.append(icon, element('div', 'ds-empty-title', page.t('no_results')),
            element('div', 'ds-empty-desc', page.t('no_results_description')));
        return state;
    }

    function action(label, className = smallButtonClass) {
        const button = element('button', className, label);
        button.type = 'button';
        return button;
    }

    function reportNote(page, text, warning = false) {
        const line = element('p', warning ? 'alert alert-warning py-2 small mb-0 rc-period-warning' : 'rc-note');
        line.append(page.icon('info-circle'), document.createTextNode(text));
        return line;
    }

    function urlWithParams(path, values) {
        const url = new URL(path, window.location.href);
        Object.entries(values).forEach(([key, value]) => {
            if (Array.isArray(value)) {
                value.forEach(item => url.searchParams.append(key + '[]', item));
                if (value.length === 0) url.searchParams.append(key + '[]', '0');
            } else {
                url.searchParams.set(key, value);
            }
        });
        return url;
    }

    function replaceTokens(text, tokens) {
        return String(text).replace(/\{[^}]+\}/g, token => tokens[token] ?? token);
    }

    function cellValue(value) {
        return value && typeof value === 'object' ? value.label ?? value.value ?? null : value;
    }

    function safeHref(url) {
        try {
            const href = new URL(url, window.location.href);
            return ['http:', 'https:'].includes(href.protocol) ? href.href : null;
        } catch {
            return null;
        }
    }

    function downloadCsv(report, meta, tables) {
        const quote = (text, untrusted = true) => {
            const value = String(text ?? '');
            const guarded = untrusted && /^[\t\r\n ]*[=+\-@]|^[\t\r\n]/.test(value) ? "'" + value : value;
            return '"' + guarded.replaceAll('"', '""') + '"';
        };
        const lines = [];
        for (const {title, columns, rows, display} of tables) {
            if (lines.length) lines.push('');
            if (title) lines.push(quote(title));
            lines.push(columns.map(column => quote(column.label)).join(','));
            for (const row of rows) {
                lines.push(columns.map(column => {
                    const value = row[column.key];
                    return quote(value == null ? '' : display(value, column), typeof cellValue(value) !== 'number');
                }).join(','));
            }
        }
        const blob = new Blob(['\ufeff', lines.join('\r\n')], {type: 'text/csv;charset=utf-8'});
        const href = URL.createObjectURL(blob);
        const link = element('a');
        link.href = href;
        link.download = [report, meta.from, meta.to].filter(Boolean).join('-') + '.csv';
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(href), 1000);
    }

    function printReport(page, meta, summary, build) {
        const sheet = element('section', 'rc rc-print-sheet');
        sheet.dir = page.root.dir;
        sheet.append(element('h1', '', page.config.title));
        if (meta.title) sheet.append(element('h2', '', meta.title));
        if (meta.subtitle) sheet.append(element('p', '', meta.subtitle));
        if (meta.from && meta.to) {
            sheet.append(element('p', '', page.t('date_range', {from: meta.from, to: meta.to})));
        }
        if (summary) sheet.append(element('p', '', summary));
        build(sheet);
        document.body.append(sheet);
        document.body.classList.add('rc-printing');
        window.addEventListener('afterprint', () => {
            sheet.remove();
            document.body.classList.remove('rc-printing');
        }, {once: true});
        window.print();
    }

    class ReportTable {
        constructor(page, payload, settings) {
            this.page = page;
            this.payload = payload;
            this.settings = settings;
            this.key = settings.drill ? page.config.layoutKey + '.' + settings.drill : page.config.layoutKey;
            this.columns = payload.columns;
            this.meta = payload.meta;
            this.selected = new Set();
            this.filters = new Map();
            this.search = '';
            this.sort = null;
            this.pageNumber = 1;
            this.showFilters = Boolean(settings.picker);
            this.saved = null;
            this.defaultSize = pageSizes.includes(this.meta.page_size) ? this.meta.page_size : 25;
            this.node = element('section', settings.drill ? 'card mb-3 rc-result-card rc-drill' : 'card mb-3 rc-result-card rc-results');
            this.prepareLayout(null);
            this.render();
        }

        t(key, values) {
            return this.page.t(key, values);
        }

        async loadLayout() {
            const initial = this.layoutSignature();
            this.layoutPending = true;
            this.updateLayoutStatus();
            try {
                const value = await this.page.getPreference(this.key);
                this.saved = value && typeof value === 'object' ? value : null;
                if (this.layoutSignature() === initial && this.saved && this.node.isConnected) {
                    // Preserve other table interactions that may happen while the preference loads.
                    this.prepareLayout(this.saved);
                    this.render();
                } else if (this.node.isConnected) {
                    this.updateLayoutStatus();
                }
            } catch {
                if (this.node.isConnected) this.setFeedback(this.t('error'));
            } finally {
                this.layoutPending = false;
                if (this.node.isConnected) this.updateLayoutStatus();
            }
        }

        prepareLayout(saved) {
            const byKey = new Map(this.columns.map(column => [column.key, column]));
            const ordered = Array.isArray(saved?.order) ? saved.order : [];
            this.order = [...new Set([...ordered, ...byKey.keys()])].filter(key => byKey.has(key));
            this.visible = new Set(this.columns.filter(column => {
                const setting = saved?.visibility?.[column.key];
                return typeof setting === 'boolean' ? setting : column.default_visible !== false;
            }).map(column => column.key));
            if (!this.visible.size && this.order.length) this.visible.add(this.order[0]);
            for (const key of this.filters.keys()) {
                if (!this.visible.has(key)) this.filters.delete(key);
            }
            if (this.sort && !this.visible.has(this.sort.key)) this.sort = null;
            this.size = pageSizes.includes(saved?.page_size) ? saved.page_size : this.defaultSize;
            this.baseline = this.layoutSignature();
        }

        layoutSignature() {
            return JSON.stringify([this.order, this.order.map(key => this.visible.has(key)), this.size]);
        }

        async saveLayout(restore = false) {
            const current = this.layoutSignature();
            const order = [...this.order];
            const visibility = {...this.saved?.visibility};
            order.forEach(key => { visibility[key] = this.visible.has(key); });
            const previousOrder = Array.isArray(this.saved?.order) ? this.saved.order : [];
            const layout = restore ? null : {
                order: [...order, ...previousOrder.filter(key => !order.includes(key))],
                visibility,
                page_size: this.size,
            };
            this.layoutPending = true;
            this.updateLayoutStatus();
            this.setFeedback('');
            try {
                await this.page.putPreference(this.key, layout);
                this.saved = layout;
                if (restore) {
                    this.prepareLayout(null);
                    this.pageNumber = 1;
                    this.render();
                } else {
                    this.baseline = current;
                }
            } catch {
                this.setFeedback(this.t('error'));
            } finally {
                this.layoutPending = false;
                this.updateLayoutStatus();
            }
        }

        render() {
            const focused = this.node.contains(document.activeElement) ? document.activeElement : null;
            const focusSelector = focused?.getAttribute('data-rc-focus');
            this.node.replaceChildren();
            const body = element('div', 'card-body');
            if (this.settings.drill) this.renderDrillHeader(body);
            else if (!this.settings.picker) {
                const heading = element('div', 'card-header rc-results-heading');
                heading.append(element('h2', 'h5 mb-0 rc-results-title', this.t('results')));
                if (this.meta.print_label) {
                    const print = action(this.t(this.meta.print_label), toolbarButtonClass);
                    print.prepend(this.page.icon('printer'));
                    print.addEventListener('click', () => this.print());
                    heading.append(print);
                }
                this.node.append(heading);
                if (this.meta.line) body.append(element('p', 'rc-note mt-0 mb-2', this.meta.line));
            } else if (this.meta.title) {
                this.node.append(element('h2', 'card-header h5 mb-0 rc-results-title', this.meta.title));
            }

            this.node.append(body);
            this.feedback = element('small', 'd-block text-danger mb-2 rc-error');
            this.feedback.hidden = true;
            this.feedback.setAttribute('role', 'status');
            body.append(this.feedback);

            if (!this.settings.picker) {
                if (this.canSelect()) this.renderSelection(body);
                this.renderToolbar(body);
            }
            this.scroll = element('div', 'table-responsive rc-table-scroll');
            this.table = element('table', tableClass);
            this.scroll.append(this.table);
            this.empty = emptyResults(this.page);
            this.pagination = element('div', 'rc-pagination');
            body.append(this.scroll, this.empty, this.pagination);
            this.renderTable();

            if (this.columns.some(column => column.drill && column.type === 'link'
                && this.payload.rows.some(row => typeof cellValue(row[column.key]) === 'number'))) {
                body.append(reportNote(this.page, this.t('drill_hint')));
            }
            (this.payload.notes ?? []).forEach(note => {
                body.append(reportNote(this.page, note, this.meta.period_warnings?.includes(note)));
            });
            if (focusSelector) {
                this.node.querySelector('[data-rc-focus="' + CSS.escape(focusSelector) + '"]')?.focus({preventScroll: true});
            }
        }

        renderDrillHeader(body) {
            const heading = element('div', 'card-header rc-drill-heading');
            const title = element('h2', 'h5 mb-0', this.meta.title ?? this.t('records'));
            title.tabIndex = -1;
            heading.append(title);
            const buttons = element('div', 'rc-drill-actions');
            if (this.meta.refresh) {
                const refresh = action(this.t('refresh'));
                refresh.addEventListener('click', () => this.settings.refresh());
                buttons.append(refresh);
            }
            if (this.meta.excel) {
                const excel = action(this.t('excel'));
                excel.addEventListener('click', () => this.exportCsv());
                buttons.append(excel);
            }
            if (this.meta.back || this.settings.depth > 0) {
                const back = action(this.t('back_drill'));
                back.addEventListener('click', this.settings.close);
                buttons.append(back);
            }
            const close = action(this.t('close'));
            close.prepend(this.page.icon('x-lg'));
            close.addEventListener('click', this.settings.close);
            buttons.append(close);
            heading.append(buttons);
            this.node.append(heading);
            if (this.meta.breadcrumb) {
                const label = Array.isArray(this.meta.breadcrumb) ? this.meta.breadcrumb.join(' › ') : this.meta.breadcrumb;
                body.append(element('p', 'small text-muted mb-2', label));
            }
            if (this.meta.subtitle) body.append(element('p', 'text-muted mb-2', this.meta.subtitle));
            if (this.meta.summary?.length) body.append(this.buildSummary());
            if (this.meta.virtual_filter) {
                const form = element('form', 'form-inline rc-toolbar');
                const titleFilter = element('input', 'form-control form-control-sm rc-search');
                titleFilter.type = 'search';
                titleFilter.maxLength = 255;
                titleFilter.placeholder = this.t('item_title');
                titleFilter.setAttribute('aria-label', this.t('item_title'));
                titleFilter.value = this.settings.filters.drill_title ?? '';
                const status = element('select', 'form-control form-control-sm');
                status.setAttribute('aria-label', this.t('status'));
                for (const value of ['', 'scheduled', 'completed', 'cancelled']) {
                    const option = element('option', '', this.t(value ? value + '_status' : 'all'));
                    option.value = value;
                    status.append(option);
                }
                status.value = this.settings.filters.drill_status ?? '';
                const search = action(this.t('search_action'), 'btn btn-primary btn-sm');
                search.type = 'submit';
                form.append(titleFilter, status, search);
                form.addEventListener('submit', event => {
                    event.preventDefault();
                    this.settings.refresh({drill_title: titleFilter.value, drill_status: status.value});
                });
                body.append(form);
            }
        }

        buildSummary() {
            const summary = element('dl', 'rc-summary');
            this.meta.summary.forEach(item => {
                const card = element('div', 'bg-light rounded p-2');
                card.append(element('dt', 'small text-muted', item.label), element('dd', 'mb-0 font-weight-bold', item.value ?? '—'));
                summary.append(card);
            });
            return summary;
        }

        canSelect() {
            return Boolean(this.meta.selectable);
        }

        renderSelection(body) {
            const bar = element('div', 'd-flex flex-wrap align-items-center rc-gap rc-selection-bar');
            this.selectionCount = element('span', 'badge ds-badge-gold');
            this.selectionCount.setAttribute('aria-live', 'polite');
            this.sendButton = null;
            bar.append(this.selectionCount);
            if (this.meta.send_kind && this.page.dialog) {
                this.sendButton = action(this.page.config.strings.send_titles[this.meta.send_kind], 'btn btn-primary btn-sm');
                this.sendButton.addEventListener('click', () => this.page.openMessage(this));
                bar.append(this.sendButton);
            }
            body.append(bar);
            this.updateSelection();
        }

        updateSelection() {
            if (!this.canSelect()) return;
            if (this.selectionCount) this.selectionCount.textContent = this.t(this.meta.send_kind === 'reminder' ? 'selected_teachers' : 'selected', {count: this.selected.size});
            if (this.sendButton) this.sendButton.disabled = !this.selected.size;
            if (this.togglePage) {
                const ids = this.pageRows.filter(row => row._select_id != null).map(row => row._select_id);
                const checked = ids.filter(id => this.selected.has(id)).length;
                this.togglePage.disabled = !ids.length;
                this.togglePage.checked = Boolean(ids.length && checked === ids.length);
                this.togglePage.indeterminate = checked > 0 && checked !== ids.length;
            }
        }

        renderToolbar(body) {
            const toolbar = element('div', 'rc-toolbar rc-results-toolbar');
            const search = element('input', 'form-control form-control-sm rc-search');
            search.type = 'search';
            search.placeholder = this.t('search_results');
            search.setAttribute('aria-label', search.placeholder);
            search.value = this.search;
            search.setAttribute('data-rc-focus', 'search');
            search.addEventListener('input', () => {
                this.search = search.value;
                this.pageNumber = 1;
                this.renderRows();
            });
            const searchField = element('div', 'rc-search-field');
            searchField.append(this.page.icon('search'), search);
            toolbar.append(searchField);

            const chooser = element('details', 'rc-chooser');
            chooser.open = Boolean(this.chooserOpen);
            const summary = element('summary', toolbarButtonClass);
            summary.append(this.page.icon('layout-three-columns'), document.createTextNode(this.t('columns')));
            this.columnCount = element('span', 'badge ds-badge-info', this.visible.size + '/' + this.columns.length);
            summary.append(this.columnCount);
            const choices = element('div', 'dropdown-menu rc-column-choices');
            chooser.append(summary, choices);
            chooser.addEventListener('toggle', () => {
                if (!chooser.isConnected) return;
                this.chooserOpen = chooser.open;
                summary.classList.toggle('active', chooser.open);
                if (chooser.open) {
                    const bounds = chooser.getBoundingClientRect();
                    const available = this.page.root.dir === 'rtl' ? bounds.right : window.innerWidth - bounds.left;
                    chooser.classList.toggle('rc-chooser-align-end', available < choices.offsetWidth);
                }
            });
            this.renderChoices(choices);
            toolbar.append(chooser);

            const sizeLabel = element('label', 'd-inline-flex align-items-center rc-gap mb-0 text-nowrap');
            sizeLabel.append(document.createTextNode(this.t('page_size')));
            const sizes = element('select', 'form-control form-control-sm w-auto');
            sizes.setAttribute('aria-label', this.t('page_size'));
            pageSizes.forEach(size => {
                const option = element('option', '', size);
                option.value = size;
                option.selected = size === this.size;
                sizes.append(option);
            });
            sizes.addEventListener('change', () => {
                this.size = Number(sizes.value);
                this.pageNumber = 1;
                this.renderRows();
                this.updateLayoutStatus();
            });
            sizeLabel.append(sizes);
            toolbar.append(sizeLabel);

            const filter = this.toolbarButton(toolbar, 'filter_columns', 'funnel', () => {
                this.showFilters = !this.showFilters;
                setPressed(filter, this.showFilters);
                if (!this.showFilters) this.filters.clear();
                this.pageNumber = 1;
                this.renderTable();
            });
            setPressed(filter, this.showFilters);
            this.toolbarButton(toolbar, 'export', 'download', () => this.exportCsv());
            this.toolbarButton(toolbar, 'print', 'printer', () => this.print());
            this.saveButton = this.toolbarButton(toolbar, 'save_layout', 'floppy', () => this.saveLayout());
            this.restoreButton = this.toolbarButton(toolbar, 'restore_layout', 'arrow-counterclockwise', () => this.saveLayout(true));
            this.layoutStatus = element('small', 'text-muted rc-layout-status');
            this.layoutStatus.setAttribute('role', 'status');
            toolbar.append(this.layoutStatus);
            body.append(toolbar);
            this.updateLayoutStatus();
        }

        toolbarButton(toolbar, key, icon, callback) {
            const button = action(this.t(key), toolbarButtonClass);
            button.prepend(this.page.icon(icon));
            button.addEventListener('click', callback);
            toolbar.append(button);
            return button;
        }

        renderChoices(container, focusKey = null) {
            container.replaceChildren();
            this.order.forEach((key, index) => {
                const column = this.columns.find(item => item.key === key);
                const row = element('div', 'rc-column-choice');
                const label = element('label');
                const checkbox = element('input');
                checkbox.type = 'checkbox';
                checkbox.checked = this.visible.has(key);
                checkbox.disabled = checkbox.checked && this.visible.size === 1;
                checkbox.addEventListener('change', () => {
                    if (checkbox.checked) this.visible.add(key);
                    else {
                        this.visible.delete(key);
                        this.filters.delete(key);
                        if (this.sort?.key === key) this.sort = null;
                    }
                    this.pageNumber = 1;
                    this.columnCount.textContent = this.visible.size + '/' + this.columns.length;
                    this.renderChoices(container, key);
                    this.renderTable();
                    this.updateLayoutStatus();
                });
                label.append(checkbox, document.createTextNode(column.label));
                row.append(label);
                if (focusKey === key) checkbox.dataset.restoreFocus = 'true';
                [-1, 1].forEach(direction => {
                    const labelText = this.t(direction < 0 ? 'move_up' : 'move_down') + ' · ' + column.label;
                    const move = action(direction < 0 ? '↑' : '↓');
                    move.title = labelText;
                    move.setAttribute('aria-label', labelText);
                    const target = index + direction;
                    move.disabled = target < 0 || target >= this.order.length;
                    move.addEventListener('click', () => {
                        [this.order[index], this.order[target]] = [this.order[target], this.order[index]];
                        this.renderChoices(container, key);
                        this.renderTable();
                        this.updateLayoutStatus();
                    });
                    row.append(move);
                });
                container.append(row);
            });
            container.querySelector('[data-restore-focus]')?.focus({preventScroll: true});
        }

        setFeedback(message) {
            this.feedback.classList.remove('rc-success', 'text-success');
            this.feedback.classList.add('text-danger');
            this.feedback.textContent = message;
            this.feedback.hidden = !message;
        }

        updateLayoutStatus() {
            const changed = this.layoutSignature() !== this.baseline;
            this.layoutStatus.textContent = this.t(changed ? 'layout_dirty' : this.saved ? 'layout_saved' : 'layout_default');
            this.saveButton.disabled = this.layoutPending || !changed;
            this.restoreButton.disabled = this.layoutPending || (!changed && !this.saved);
        }

        get visibleColumns() {
            const columns = new Map(this.columns.map(column => [column.key, column]));
            return this.order.filter(key => this.visible.has(key)).map(key => columns.get(key));
        }

        display(value, column) {
            const raw = cellValue(value);
            if (raw == null) return '—';
            if (['percent', 'bar'].includes(column.type) && !column.count_bar && typeof raw === 'number') {
                return (Number.isInteger(column.decimals) ? raw.toFixed(column.decimals) : raw) + '%';
            }
            return String(raw);
        }

        filteredRows() {
            const visible = this.visibleColumns;
            const normalize = text => text.toLocaleLowerCase(this.page.config.locale).normalize('NFKC');
            const search = normalize(this.search.trim());
            const filters = [...this.filters].map(([key, text]) => [key, normalize(text.trim())]);
            const matches = (row, column, term) => normalize(this.display(row[column.key], column)).includes(term);
            const rows = this.payload.rows.filter(row =>
                (!search || visible.some(column => matches(row, column, search))) &&
                filters.every(([key, term]) => !term || matches(row, visible.find(column => column.key === key), term)));
            if (this.sort) {
                const {key, direction} = this.sort;
                rows.sort((left, right) => {
                    const a = cellValue(left[key]);
                    const b = cellValue(right[key]);
                    if (a == null) return b == null ? 0 : 1;
                    if (b == null) return -1;
                    const compare = typeof a === 'number' && typeof b === 'number'
                        ? a - b : this.page.collator.compare(String(a), String(b));
                    return direction * compare;
                });
            }
            return rows;
        }

        renderTable() {
            const columns = this.visibleColumns;
            this.table.replaceChildren(this.buildHeader(columns));
            this.body = element('tbody');
            this.table.append(this.body);
            if (this.payload.totals) this.table.append(this.buildTotals(columns));
            this.renderRows();
        }

        buildHeader(columns, print = false) {
            const head = element('thead');
            const top = element('tr');
            head.append(top);
            const grouped = columns.some(column => column.group);
            const lower = grouped ? element('tr') : top;
            if (grouped) head.append(lower);

            if (this.canSelect() && !print) {
                const selection = element('th', 'rc-select-cell');
                selection.scope = 'col';
                selection.rowSpan = grouped ? 2 : 1;
                this.togglePage = element('input');
                this.togglePage.type = 'checkbox';
                this.togglePage.setAttribute('aria-label', this.t('select_page'));
                this.togglePage.addEventListener('change', () => {
                    this.pageRows.forEach(row => {
                        if (row._select_id == null) return;
                        if (this.togglePage.checked) this.selected.add(row._select_id);
                        else this.selected.delete(row._select_id);
                    });
                    this.renderRows();
                });
                selection.append(this.togglePage);
                top.append(selection);
            }

            let groupCell = null;
            let groupName = null;
            columns.forEach(column => {
                let row = top;
                if (column.group) {
                    if (column.group === groupName) groupCell.colSpan += 1;
                    else {
                        groupCell = element('th', '', column.group);
                        groupCell.scope = 'colgroup';
                        top.append(groupCell);
                        groupName = column.group;
                    }
                    row = lower;
                } else {
                    groupName = null;
                }
                const header = element('th');
                header.scope = 'col';
                if (grouped && !column.group) header.rowSpan = 2;
                row.append(header);
                if (!print && column.sortable) {
                    const active = this.sort?.key === column.key;
                    const direction = active ? this.sort.direction : 0;
                    const sort = action(column.label + ' ' + (direction === 1 ? '↑' : direction === -1 ? '↓' : '↕'), 'rc-sort');
                    header.setAttribute('aria-sort', direction === 1 ? 'ascending' : direction === -1 ? 'descending' : 'none');
                    sort.dataset.sortKey = column.key;
                    sort.addEventListener('click', () => {
                        this.sort = {key: column.key, direction: direction === 1 ? -1 : 1};
                        this.pageNumber = 1;
                        this.renderTable();
                        this.table.querySelector('[data-sort-key="' + CSS.escape(column.key) + '"]')?.focus();
                    });
                    header.append(sort);
                } else header.textContent = column.label;
            });

            if (this.showFilters && !print) {
                const row = element('tr', 'rc-column-filters');
                if (this.canSelect()) row.append(element('th'));
                columns.forEach(column => {
                    const cell = element('th');
                    const input = element('input', 'form-control form-control-sm');
                    input.type = 'search';
                    input.setAttribute('aria-label', column.label);
                    input.value = this.filters.get(column.key) ?? '';
                    input.addEventListener('input', () => {
                        this.filters.set(column.key, input.value);
                        this.pageNumber = 1;
                        this.renderRows();
                    });
                    cell.append(input);
                    row.append(cell);
                });
                head.append(row);
            }
            return head;
        }

        renderRows() {
            const rows = this.filteredRows();
            const columns = this.visibleColumns;
            const pageCount = Math.max(1, Math.ceil(rows.length / this.size));
            this.pageNumber = Math.min(this.pageNumber, pageCount);
            const start = (this.pageNumber - 1) * this.size;
            this.pageRows = rows.slice(start, start + this.size);
            this.body.replaceChildren(...this.pageRows.map(row => this.buildRow(row, columns)));
            this.empty.hidden = rows.length > 0;

            const range = element('small', 'text-muted', this.t('shown', {
                first: rows.length ? start + 1 : 0, last: start + this.pageRows.length, count: rows.length,
            }));
            const controls = element('ul', 'pagination pagination-sm align-items-center mb-0');
            for (const [key, delta, disabled] of [
                ['previous', -1, this.pageNumber <= 1], ['next', 1, this.pageNumber >= pageCount],
            ]) {
                const item = element('li', 'page-item' + (disabled ? ' disabled' : ''));
                const button = action(this.t(key), 'page-link');
                button.disabled = disabled;
                button.addEventListener('click', () => this.changePage(delta));
                item.append(button);
                if (delta === 1) {
                    const current = element('li');
                    const label = element('span', 'small text-muted px-2', this.t('page', {page: this.pageNumber, pages: pageCount}));
                    label.setAttribute('aria-current', 'page');
                    current.append(label);
                    controls.append(current);
                }
                controls.append(item);
            }
            this.pagination.replaceChildren(range, controls);
            this.updateSelection();
        }

        changePage(delta) {
            this.pageNumber += delta;
            this.scroll.scrollTop = 0;
            this.renderRows();
            const actions = this.pagination.querySelectorAll('button:not(:disabled)');
            (delta > 0 ? actions[actions.length - 1] : actions[0])?.focus();
        }

        buildRow(row, columns, print = false) {
            const tr = element('tr');
            const id = row._select_id;
            if (this.canSelect() && !print) {
                const td = element('td', 'rc-select-cell');
                const checkbox = element('input');
                checkbox.type = 'checkbox';
                checkbox.setAttribute('aria-label', this.t('select_row'));
                checkbox.disabled = id == null;
                checkbox.checked = this.selected.has(id);
                tr.classList.toggle('rc-selected', checkbox.checked);
                checkbox.addEventListener('change', () => {
                    if (checkbox.checked) this.selected.add(id);
                    else this.selected.delete(id);
                    tr.classList.toggle('rc-selected', checkbox.checked);
                    this.updateSelection();
                });
                td.append(checkbox);
                tr.append(td);
            }
            columns.forEach(column => {
                const value = row[column.key];
                const text = this.display(value, column);
                const td = element('td', ['name', 'teacher_name'].includes(column.key) ? 'font-weight-bold rc-name-cell' : '');
                if (row._danger?.includes(column.key)) td.classList.add('rc-danger', 'text-danger');
                if (column.drill && value != null && !print) {
                    const button = action(text, column.type === 'button' ? smallButtonClass : 'rc-cell-link');
                    button.addEventListener('click', () => {
                        const params = Object.fromEntries((column.drill_params ?? [])
                            .filter(key => row[key] != null).map(key => [key, row[key]]));
                        this.page.openDrill(this, column.drill, {...params, ...column.drill_values}, button);
                    });
                    td.append(button);
                } else if (value != null && !print && ['link', 'button'].includes(column.type) && typeof value === 'object' && value.url && safeHref(value.url)) {
                    const link = element('a', column.type === 'button' ? smallButtonClass : 'rc-cell-link', text);
                    link.href = safeHref(value.url);
                    td.append(link);
                } else if (column.type === 'rank' && value != null) {
                    const badge = element('span', 'badge badge-pill rc-rank', text);
                    badge.dataset.rank = value;
                    td.append(badge);
                } else if (column.type === 'badge' && value != null) {
                    td.append(element('span', 'badge ds-badge-info rc-cell-badge', text));
                } else if (column.type === 'bar' && value != null && Number.isFinite(Number(value.value ?? value))) {
                    const progress = element('progress', 'rc-progress');
                    progress.max = 100;
                    progress.value = Number(row._bars?.[column.key] ?? value.value ?? value);
                    progress.setAttribute('aria-label', column.label);
                    td.append(progress, element('span', '', text));
                } else td.textContent = text;
                tr.append(td);
            });
            return tr;
        }

        buildTotals(columns, print = false) {
            const foot = element('tfoot');
            const row = element('tr');
            if (this.canSelect() && !print) row.append(element('td'));
            const totals = this.payload.totals;
            const labelIndex = columns.findIndex(column => totals[column.key] == null);
            if (labelIndex === -1) {
                const label = element('th', '', this.t('total'));
                label.colSpan = columns.length + Number(this.canSelect() && !print);
                const labelRow = element('tr');
                labelRow.append(label);
                foot.append(labelRow);
            }
            columns.forEach((column, index) => {
                if (index === labelIndex) {
                    const label = element('th', '', this.t('total'));
                    label.scope = 'row';
                    row.append(label);
                } else row.append(element('td', '', this.display(totals[column.key], column)));
            });
            foot.append(row);
            return foot;
        }

        exportCsv() {
            const columns = this.visibleColumns;
            downloadCsv(this.page.config.report, this.meta, [{
                columns, rows: this.filteredRows(), display: (value, column) => this.display(value, column),
            }]);
        }

        print() {
            printReport(this.page, this.meta, this.settings.summary, sheet => {
                if (this.meta.summary?.length) sheet.append(this.buildSummary());
                const table = element('table', tableClass);
                const columns = this.visibleColumns;
                const body = element('tbody');
                body.append(...this.filteredRows().map(row => this.buildRow(row, columns, true)));
                table.append(this.buildHeader(columns, true), body);
                if (this.payload.totals) table.append(this.buildTotals(columns, true));
                sheet.append(table);
                (this.payload.notes ?? []).forEach(note => {
                    sheet.append(reportNote(this.page, note, this.meta.period_warnings?.includes(note)));
                });
            });
        }
    }

    class LessonPrepView {
        constructor(page, payload, summary) {
            this.page = page;
            this.payload = payload;
            this.meta = payload.meta;
            this.summary = summary;
            this.node = element('section', 'rc-prep-view');
            this.reportSections = element('div');
            this.search = '';
            this.filter = 'all';
            this.node.append(this.navigation());
            if (this.meta.custom === 'daily') {
                this.node.append(this.stats(), this.dailyToolbar());
            }
            this.node.append(this.reportSections);
            this.renderTables();
            for (const note of payload.notes) {
                this.node.append(reportNote(this.page, note, this.meta.period_warnings?.includes(note)));
            }
        }

        t(key, values) {
            return this.page.t(key, values);
        }

        button(label, callback, style = smallButtonClass) {
            const button = action(label, style);
            button.addEventListener('click', callback);
            return button;
        }

        selectDate(date) {
            if (!date) return;
            this.page.form.querySelector('[data-prep-date]').value = date;
            this.page.runReport();
        }

        moveWeek(offset) {
            const date = new Date(this.meta.selected_day.date + 'T00:00:00Z');
            date.setUTCDate(date.getUTCDate() + offset * 7);
            this.selectDate(date.toISOString().slice(0, 10));
        }

        dateText(day) {
            return [day.hijri, day.date].filter(Boolean).join(' | ');
        }

        navigation() {
            const daily = this.meta.custom === 'daily';
            const nav = element('section', 'card mb-3');
            const body = element('div', 'card-body');
            nav.append(body);
            const heading = element('div', 'rc-prep-heading');
            const {days, selected_day: selected} = this.meta;
            const gregorian = this.t('week_line', {from: this.meta.week_start, to: this.meta.week_end});
            const range = days[0].hijri
                ? this.t('week_line', {from: days[0].hijri, to: days[4].hijri}) + ' (' + this.meta.week_start + ' – ' + this.meta.week_end + ')'
                : gregorian;
            heading.append(element('h2', 'h5 mb-0', daily ? selected.weekday + ' – ' + this.dateText(selected) : range));
            const controls = element('div', 'rc-prep-controls');
            const date = element('input', 'form-control form-control-sm');
            date.type = 'date';
            date.value = selected.date;
            date.setAttribute('aria-label', this.t(daily ? 'date' : 'jump_week'));
            date.addEventListener('change', () => this.selectDate(date.value));
            if (!daily) {
                controls.append(this.button(this.t('prev_week'), () => this.moveWeek(-1)));
            }
            controls.append(this.button(this.t(daily ? 'today' : 'this_week'), () => this.selectDate(this.meta.today)));
            if (!daily) {
                controls.append(this.button(this.t('next_week'), () => this.moveWeek(1)), element('span', '', this.t('jump_week')));
            }
            controls.append(date);
            if (!daily) this.appendExportControls(controls);
            heading.append(controls);
            body.append(heading);
            if (!daily) return nav;

            const row = element('div', 'rc-prep-days');
            const rtl = this.page.root.dir === 'rtl';
            const previous = this.button(rtl ? '›' : '‹', () => this.moveWeek(-1));
            previous.setAttribute('aria-label', this.t('prev_week'));
            row.append(previous);
            for (const day of days) {
                const active = day.date === selected.date;
                const card = this.button('', () => this.selectDate(day.date),
                    'btn rc-prep-day ' + (active ? 'btn-primary' : 'btn-outline-secondary'));
                setPressed(card, active);
                const title = element('strong', '', day.weekday);
                if (day.today) title.append(element('span', 'badge ds-badge-gold rc-prep-today', this.t('today')));
                card.append(title, element('small', '', this.dateText(day)), this.progress(day.prep_rate),
                    element('small', '', day.prepared + '/' + day.scheduled + ' · ' + day.prep_rate + '%'));
                row.append(card);
            }
            const next = this.button(rtl ? '‹' : '›', () => this.moveWeek(1));
            next.setAttribute('aria-label', this.t('next_week'));
            row.append(next);
            body.append(row);
            return nav;
        }

        progress(rate, style = '') {
            const bar = element('progress', 'rc-progress rc-prep-progress ' + style);
            bar.max = 100;
            bar.value = rate;
            bar.setAttribute('aria-label', this.t('prep_rate'));
            return bar;
        }

        stats() {
            const stats = this.meta.stats;
            const block = element('section', 'card mb-3');
            const body = element('div', 'card-body');
            block.append(body);
            const cards = element('dl', 'rc-summary rc-prep-stats');
            for (const key of ['scheduled', 'prepared', 'unprepared', 'not_yet', 'prep_rate']) {
                const card = element('div', 'bg-light rounded p-2');
                const tone = {prepared: 'text-success', unprepared: 'text-danger'}[key] ?? '';
                card.append(element('dt', 'small text-muted', this.t(key)),
                    element('dd', 'mb-0 font-weight-bold ' + tone, stats[key] + (key === 'prep_rate' ? '%' : '')));
                cards.append(card);
            }
            body.append(cards, this.progress(stats.prep_rate, 'rc-prep-overall'),
                element('p', 'text-muted mb-0', this.t('prep_progress', {rate: stats.prep_rate, prepared: stats.prepared, scheduled: stats.scheduled})));
            return block;
        }

        dailyToolbar() {
            const section = element('section', 'card mb-3');
            const body = element('div', 'card-body');
            section.append(body);
            const toolbar = element('div', 'rc-prep-heading');
            const filters = element('div', 'rc-prep-controls');
            const search = element('input', 'form-control form-control-sm rc-search');
            search.type = 'search';
            search.placeholder = this.t('prep_search');
            search.setAttribute('aria-label', this.t('prep_search'));
            search.addEventListener('input', () => {
                this.search = search.value.trim().normalize('NFKC').toLocaleLowerCase(this.page.config.locale);
                this.renderTables();
            });
            const searchField = element('div', 'rc-search-field');
            searchField.append(this.page.icon('search'), search);
            filters.append(searchField);
            const chips = ['all', 'completed_prep', 'missing_prep'].map(key => this.button(this.t(key), event => {
                this.filter = key;
                chips.forEach(chip => setPressed(chip, chip === event.currentTarget));
                this.renderTables();
            }));
            chips.forEach((chip, index) => setPressed(chip, index === 0));
            filters.append(...chips);
            const actions = element('div', 'rc-prep-controls');
            this.appendExportControls(actions);
            toolbar.append(filters, actions);
            const legend = element('div', 'rc-prep-legend');
            for (const key of ['prepared', 'unprepared', 'not_yet']) {
                legend.append(element('span', 'badge ' + prepBadges[key], this.t(key)));
            }
            legend.append(element('small', 'text-muted', this.t('prep_chip_hint')));
            body.append(toolbar, legend);
            return section;
        }

        appendExportControls(container) {
            container.append(this.button(this.t('export_excel'), () => {
                const tables = this.tables().map(table => ({
                    ...table,
                    rows: table.totals ? [...table.rows, table.totals] : table.rows,
                    display: this.display.bind(this),
                }));
                const date = this.meta.selected_day.date;
                const meta = this.meta.custom === 'daily' ? {...this.meta, from: date, to: null} : this.meta;
                downloadCsv(this.page.config.report, meta, tables);
            }), this.button(this.t('preview_print'), () => {
                const date = this.dateText(this.meta.selected_day);
                const meta = this.meta.custom === 'daily' ? {...this.meta, from: null, to: null, subtitle: date} : this.meta;
                printReport(this.page, meta, this.summary, sheet => {
                    this.renderTables(sheet, true);
                    for (const note of this.payload.notes) {
                        sheet.append(reportNote(this.page, note, this.meta.period_warnings?.includes(note)));
                    }
                });
            }));
        }

        tables() {
            if (this.meta.custom === 'weekly') return this.meta.tables;
            const columns = [
                {key: 'row_number', label: this.t('row_number')},
                {key: 'identity', label: this.t('teacher_subjects')},
                ...Array.from({length: this.meta.max_period}, (_, i) => ({
                    key: 'period_' + (i + 1), period: i + 1,
                    label: i < 7 ? this.t('prep_period_' + (i + 1)) : this.t('period_heading', {number: i + 1}),
                })),
                {key: 'completion', label: this.t('completion')},
            ];
            const rows = this.payload.rows.filter(row => {
                const name = row.teacher_name.normalize('NFKC').toLocaleLowerCase(this.page.config.locale);
                return name.includes(this.search)
                    && (this.filter !== 'completed_prep' || row.prepared === row.scheduled)
                    && (this.filter !== 'missing_prep' || row.unprepared > 0);
            }).map(row => ({
                ...row, identity: row.teacher_name + ' · ' + row.subjects, completion: row.prepared + ' / ' + row.scheduled,
                ...Object.fromEntries(columns.filter(column => column.period).map(column => [
                    column.key, row.chips.filter(chip => chip.period === column.period)
                        .map(chip => this.t(chip.state) + ' ' + chip.class).join(' / ') || null,
                ])),
            }));
            return [{columns, rows}];
        }

        display(value, column) {
            if (value == null) return '—';
            return ['bar', 'percent'].includes(column.type) ? value + '%' : String(value);
        }

        renderTables(container = this.reportSections, print = false) {
            if (!print) {
                this.popover?.remove();
                container.replaceChildren();
            }
            for (const data of this.tables()) {
                const section = element('section', 'card mb-3');
                if (data.title) section.append(element('h3', 'card-header h5 mb-0', data.title));
                const scroll = element('div', 'table-responsive rc-table-scroll');
                const table = element('table', tableClass + ' rc-prep-table');
                table.append(this.header(data.columns));
                const body = element('tbody');
                for (const row of data.rows) body.append(this.row(row, data.columns, print));
                table.append(body);
                if (data.totals) {
                    const foot = element('tfoot');
                    foot.append(this.row(data.totals, data.columns, print));
                    table.append(foot);
                }
                scroll.append(table);
                const content = element('div', 'card-body');
                content.append(scroll);
                if (!data.rows.length) content.append(emptyResults(this.page));
                section.append(content);
                container.append(section);
            }
        }

        header(columns) {
            const head = element('thead');
            const first = element('tr');
            const second = element('tr');
            const grouped = columns.some(column => column.group);
            for (let i = 0; i < columns.length;) {
                const column = columns[i];
                if (column.group) {
                    const members = [];
                    while (columns[i]?.group === column.group) members.push(columns[i++]);
                    const cell = element('th', '', column.group);
                    cell.colSpan = members.length;
                    cell.scope = 'colgroup';
                    first.append(cell);
                    for (const member of members) second.append(element('th', '', member.label));
                } else {
                    const cell = element('th', '', column.label);
                    cell.scope = 'col';
                    cell.rowSpan = grouped ? 2 : 1;
                    first.append(cell);
                    i++;
                }
            }
            head.append(first);
            if (grouped) head.append(second);
            return head;
        }

        row(row, columns, print) {
            const tr = element('tr');
            for (const column of columns) {
                const cell = element('td');
                const value = row[column.key];
                if (column.period && !print) {
                    for (const chip of row.chips.filter(chip => chip.period === column.period)) {
                        cell.append(this.chip(row, chip));
                    }
                } else if (column.key === 'identity') {
                    cell.append(element('strong', '', row.teacher_name), element('small', 'd-block text-muted', row.subjects));
                } else if (column.type === 'bar' && value != null && !print) {
                    cell.append(this.progress(value), document.createTextNode(this.display(value, column)));
                } else {
                    cell.textContent = this.display(value, column);
                }
                tr.append(cell);
            }
            return tr;
        }

        chip(row, chip) {
            const symbol = {prepared: '✓ ', unprepared: '✕ ', not_yet: '○ '}[chip.state];
            const button = this.button(symbol + chip.class, () => {
                this.popover?.remove();
                const popup = element('div', 'dropdown-menu rc-prep-popover p-3');
                popup.setAttribute('popover', 'auto');
                popup.setAttribute('role', 'group');
                popup.setAttribute('aria-label', this.t('prep_chip_hint'));
                const close = this.button('×', () => {
                    popup.remove();
                    button.focus();
                });
                close.setAttribute('aria-label', this.t('close'));
                const heading = element('div', 'rc-prep-heading');
                heading.append(element('span', 'badge rc-prep-chip ' + prepBadges[chip.state], this.t(chip.state)), close);
                const day = this.meta.selected_day;
                popup.append(heading, element('strong', '', row.teacher_name),
                    element('p', 'text-muted', day.weekday + ' — ' + this.dateText(day) + ' — ' + this.t('period_heading', {number: chip.period})),
                    element('p', '', this.t('subject') + ' · ' + chip.subject),
                    element('p', '', this.t('class') + ' · ' + chip.class),
                    element('p', 'text-muted', chip.plan || this.t('prep_no_plan')));
                this.node.append(popup);
                this.popover = popup;
                const position = button.getBoundingClientRect();
                if (typeof popup.showPopover === 'function') popup.showPopover();
                else popup.classList.add('show');
                const maxLeft = window.innerWidth - popup.offsetWidth - 8;
                popup.style.left = Math.max(8, Math.min(maxLeft, position.left)) + 'px';
                const below = position.bottom + popup.offsetHeight + 8 <= window.innerHeight;
                popup.style.top = Math.max(8, below ? position.bottom + 4 : position.top - popup.offsetHeight - 4) + 'px';
                close.focus();
            }, 'badge rc-prep-chip ' + prepBadges[chip.state]);
            button.setAttribute('aria-label', this.t(chip.state) + ' · ' + chip.class);
            return button;
        }
    }

    class ReportsCenter {
        constructor(root, config) {
            this.root = root;
            this.config = config;
            this.collator = new Intl.Collator(config.locale, {numeric: true, sensitivity: 'base'});
            this.dialog = root.querySelector('[data-message-dialog]');
            this.form = root.querySelector('[data-report-filters]');
            this.drillContainer = root.querySelector('[data-report-drills]');
            this.drillStack = [];
            this.pins = [];
            this.setupPins();
            if (this.form) this.setupReport();
            if (this.dialog) this.setupMessage();
        }

        t(key, values = {}) {
            return (this.config.strings[key] ?? key).replace(/:[a-z_]+/gi, token => values[token.slice(1)] ?? token);
        }

        icon(name) {
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            const use = document.createElementNS(svg.namespaceURI, 'use');
            svg.classList.add('vc-ico');
            svg.setAttribute('width', '15');
            svg.setAttribute('height', '15');
            svg.setAttribute('fill', 'currentColor');
            svg.setAttribute('aria-hidden', 'true');
            use.setAttribute('href', this.config.iconUrl + '#' + name);
            svg.append(use);
            return svg;
        }

        async request(url, method = 'GET', data = null, signal = undefined) {
            const headers = {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'};
            if (data !== null) {
                headers['Content-Type'] = 'application/json';
                headers['X-CSRF-TOKEN'] = this.config.csrf;
            }
            const response = await fetch(url, {method, headers, body: data === null ? undefined : JSON.stringify(data), signal});
            if (!response.ok) {
                const details = await response.json().catch(() => null);
                const validation = response.status === 422 && Object.values(details?.errors ?? {}).flat()[0];
                throw new Error(validation || this.t('error'));
            }
            return response.json();
        }

        async getPreference(key) {
            const result = await this.request(urlWithParams(this.config.prefsUrl, {key}));
            return result.value;
        }

        putPreference(key, value) {
            return this.request(this.config.prefsUrl, 'PUT', {key, value});
        }

        async setupPins() {
            const filters = this.root.querySelectorAll('[data-group-filter]');
            filters.forEach(chip => chip.addEventListener('click', () => {
                filters.forEach(button => setPressed(button, button === chip));
                this.root.querySelectorAll('[data-report-group]').forEach(group => {
                    group.hidden = chip.dataset.groupFilter !== 'all' && group.dataset.reportGroup !== chip.dataset.groupFilter;
                });
            }));

            this.pinPending = true;
            this.renderPins();
            this.root.addEventListener('click', async event => {
                const button = event.target.closest('[data-pin]');
                if (!button || this.pinPending) return;
                const key = button.dataset.pin;
                const next = this.pins.includes(key) ? this.pins.filter(pin => pin !== key) : [...this.pins, key];
                this.pinPending = true;
                this.renderPins();
                this.setError('[data-pin-error]', '');
                try {
                    await this.putPreference(this.config.pinsKey, next);
                    this.pins = next;
                } catch (error) {
                    this.setError('[data-pin-error]', error.message);
                } finally {
                    this.pinPending = false;
                    this.renderPins();
                    this.root.querySelector('[data-pin="' + CSS.escape(key) + '"]:not(:disabled)')?.focus({preventScroll: true});
                }
            });
            try {
                const value = await this.getPreference(this.config.pinsKey);
                this.pins = Array.isArray(value) ? [...new Set(value.filter(key => typeof key === 'string'))] : [];
            } catch (error) {
                this.setError('[data-pin-error]', error.message);
            } finally {
                this.pinPending = false;
                this.renderPins();
            }
        }

        renderPins() {
            const pinned = this.root.querySelector('[data-pinned-cards]');
            if (pinned && !this.pinPending) {
                const cards = Array.from(this.root.querySelectorAll('[data-report-group] [data-report-card]'));
                const clones = this.pins.flatMap(key => {
                    const card = cards.find(item => item.dataset.reportCard === key && item.querySelector('[data-pin]'));
                    return card ? [card.cloneNode(true)] : [];
                });
                pinned.replaceChildren(...clones);
                this.root.querySelector('[data-pin-count]').textContent = clones.length;
                pinned.hidden = clones.length === 0;
                this.root.querySelector('[data-pins-empty]').hidden = !pinned.hidden;
            }
            this.root.querySelectorAll('[data-pin]').forEach(button => {
                const active = this.pins.includes(button.dataset.pin);
                const label = this.t(active ? 'unpin' : 'pin');
                const use = button.querySelector('use');
                use.setAttribute('href', this.config.iconUrl + (active ? '#pin-angle-fill' : '#pin-angle'));
                button.disabled = this.pinPending;
                button.title = label;
                button.setAttribute('aria-label', label + ' · ' + button.dataset.reportTitle);
                setPressed(button, active);
                const text = button.querySelector('[data-pin-label]');
                if (text) text.textContent = label;
            });
        }

        setError(selector, message) {
            const node = this.root.querySelector(selector);
            node.textContent = message;
            node.hidden = !message;
        }

        setupReport() {
            const prepTotals = this.form.querySelector('[data-prep-totals]');
            const updateControls = () => {
                this.form.querySelectorAll('.btn-group-toggle input[type="radio"], .rc-prep-tabs input[type="radio"]').forEach(radio => {
                    radio.closest('label').classList.toggle('active', radio.checked);
                });
                if (prepTotals) {
                    prepTotals.hidden = this.form.elements.namedItem('tab').value !== 'totals';
                    this.form.querySelector('[data-prep-date]').disabled = !prepTotals.hidden;
                    prepTotals.querySelectorAll('input').forEach(input => { input.disabled = prepTotals.hidden; });
                }
                const custom = this.form.elements.namedItem('period')?.value === 'custom';
                this.form.querySelectorAll('[data-period-date]').forEach(group => {
                    group.hidden = (group.dataset.periodDate === 'date') === custom;
                    group.querySelector('input').disabled = group.hidden || Boolean(prepTotals?.hidden);
                });
                const type = this.form.elements.namedItem('type')?.value;
                this.form.querySelectorAll('[data-except]').forEach(group => {
                    group.hidden = JSON.parse(group.dataset.except).includes(type);
                    const fieldset = group.matches('fieldset') ? group : group.querySelector('fieldset');
                    fieldset.disabled = group.hidden;
                });
                this.form.querySelectorAll('select[data-depends]:not([data-depends=""])').forEach(select => {
                    const parent = this.form.elements.namedItem(select.dataset.depends)?.value;
                    Array.from(select.options).forEach(option => {
                        option.disabled = option.hidden = Boolean(parent && option.dataset.parent && option.dataset.parent !== parent);
                    });
                    if (select.selectedOptions[0]?.disabled) select.selectedIndex = 0;
                });
            };
            this.form.addEventListener('change', updateControls);
            this.form.querySelectorAll('[data-check-all]').forEach(all => {
                const fields = [...all.closest('fieldset').querySelectorAll('input[name]')];
                all.addEventListener('change', () => fields.forEach(field => { field.checked = all.checked; }));
                fields.forEach(field => field.addEventListener('change', () => {
                    const selected = fields.filter(choice => choice.checked).length;
                    all.checked = selected === fields.length;
                    all.indeterminate = selected > 0 && !all.checked;
                }));
            });
            this.form.addEventListener('submit', event => {
                event.preventDefault();
                this.runReport();
            });
            updateControls();
            this.pickerToggle = this.root.querySelector('[data-picker-toggle]');
            this.pickerContainer = this.root.querySelector('[data-report-picker]');
            if (prepTotals) {
                this.form.addEventListener('change', event => {
                    if (!['tab', 'school_ids[]'].includes(event.target.name)) return;
                    if (prepTotals.hidden) this.runReport();
                    else {
                        this.dataRequest?.abort();
                        this.closeDrills();
                        this.root.querySelector('[data-report-results]').replaceChildren();
                        const status = this.root.querySelector('[data-report-status]');
                        status.querySelector('[data-status-title]').textContent = this.t('before_run');
                        status.querySelector('[data-status-description]').hidden = false;
                        status.hidden = false;
                    }
                });
                this.runReport();
            }
            if (this.pickerToggle) {
                this.pickerToggle.addEventListener('change', () => {
                    this.pickerContainer.hidden = !this.pickerToggle.checked;
                    this.loadPicker();
                });
                this.form.addEventListener('change', () => {
                    if (this.pickerToggle.checked) this.loadPicker();
                });
            }
        }

        formFilters() {
            const filters = {};
            this.form.querySelectorAll('input[type="checkbox"][name$="[]"]:enabled').forEach(input => {
                filters[input.name.slice(0, -2)] ??= [];
            });
            for (const [key, value] of new FormData(this.form)) {
                if (value === '') continue;
                if (key.endsWith('[]')) (filters[key.slice(0, -2)] ??= []).push(value);
                else filters[key] = value;
            }
            return filters;
        }

        async loadPicker() {
            this.pickerRequest?.abort();
            this.pickerLoading = this.pickerToggle.checked;
            this.updateRunButtons();
            if (!this.pickerLoading) return;

            const request = new AbortController();
            this.pickerRequest = request;
            const container = this.pickerContainer;
            const card = element('div', 'card mb-3');
            const body = element('div', 'card-body ds-empty');
            const icon = element('div', 'ds-empty-icon');
            icon.append(this.icon('people'));
            const status = element('div', 'ds-empty-title', this.t('loading'));
            status.setAttribute('role', 'status');
            body.append(icon, status);
            card.append(body);
            container.replaceChildren(card);
            const filters = this.formFilters();
            try {
                const payload = await this.request(urlWithParams(this.config.pickerUrl, filters), 'GET', null, request.signal);
                if (request.signal.aborted) return;
                const table = new ReportTable(this, payload, {picker: true});
                const previous = this.pickerTable?.selected;
                if (previous?.size) {
                    table.selected = new Set(payload.rows.map(row => row._select_id).filter(id => previous.has(id)));
                    table.renderRows();
                }
                this.pickerTable = table;
                container.replaceChildren(table.node);
            } catch (error) {
                if (!request.signal.aborted) {
                    status.classList.add('text-danger');
                    status.textContent = error.message;
                    this.pickerTable = null;
                }
            } finally {
                if (this.pickerRequest === request) {
                    this.pickerLoading = false;
                    this.updateRunButtons();
                }
            }
        }

        updateRunButtons() {
            this.root.querySelectorAll('[data-report-filters] [type="submit"], [data-report-rerun]').forEach(button => {
                button.disabled = this.reportRunning || this.pickerLoading;
            });
        }

        filterSummary() {
            const parts = [];
            for (const field of this.form.elements) {
                if (!field.name || field.disabled || field.type === 'date') continue;
                if (field.tagName === 'SELECT' && field.value) {
                    parts.push(field.selectedOptions[0].textContent.trim());
                } else if (['radio', 'checkbox'].includes(field.type) && field.checked) {
                    parts.push(field.closest('label')?.textContent.trim());
                } else if (field.type === 'search' && field.value) {
                    parts.push(field.labels[0].textContent.trim() + ' ' + field.value);
                }
            }
            return parts.filter(Boolean).join(' · ');
        }

        async runReport() {
            this.dataRequest?.abort();
            const request = new AbortController();
            this.dataRequest = request;
            const filters = this.formFilters();
            const pickedIds = this.pickerToggle?.checked ? [...(this.pickerTable?.selected ?? [])] : [];
            const summary = this.filterSummary();
            const results = this.root.querySelector('[data-report-results]');
            const status = this.root.querySelector('[data-report-status]');
            this.reportRunning = true;
            this.updateRunButtons();
            this.setError('[data-report-error]', '');
            this.closeDrills();
            results.replaceChildren();
            status.hidden = false;
            status.querySelector('[data-status-title]').textContent = this.t('loading');
            status.querySelector('[data-status-description]').hidden = true;
            try {
                const payload = pickedIds.length
                    ? await this.request(this.config.dataUrl, 'POST', {...filters, [this.config.pickerField]: pickedIds}, request.signal)
                    : await this.request(urlWithParams(this.config.dataUrl, filters), 'GET', null, request.signal);
                if (request.signal.aborted) return;
                if (payload.meta.custom) {
                    results.append(new LessonPrepView(this, payload, summary).node);
                } else {
                    const table = new ReportTable(this, payload, {filters, summary});
                    results.append(table.node);
                    table.loadLayout();
                }
                status.hidden = true;
            } catch (error) {
                if (request.signal.aborted) return;
                status.hidden = true;
                this.setError('[data-report-error]', error.message);
            } finally {
                if (this.dataRequest === request) {
                    this.reportRunning = false;
                    this.updateRunButtons();
                }
            }
        }

        closeDrills(depth = 0) {
            this.drillRequest?.abort();
            this.drillStack.splice(depth).forEach(table => table.node.remove());
            this.drillParent?.setFeedback('');
        }

        async openDrill(parent, drill, params, trigger) {
            const depth = parent.settings.drill ? parent.settings.depth + 1 : 0;
            this.closeDrills(depth);
            const request = new AbortController();
            this.drillRequest = request;
            const filters = {...parent.settings.filters, ...params};
            const url = urlWithParams(this.config.drillUrl.replace('__drill__', encodeURIComponent(drill)), filters);
            this.drillParent = parent;
            parent.setFeedback(this.t('loading'));
            try {
                const payload = await this.request(url, 'GET', null, request.signal);
                if (request.signal.aborted || !parent.node.isConnected) return;
                const table = new ReportTable(this, payload, {
                    drill, depth, filters, summary: parent.settings.summary,
                    close: () => {
                        this.closeDrills(depth);
                        trigger.focus();
                    },
                    refresh: (extra = {}) => this.openDrill(parent, drill, {...params, ...extra}, trigger),
                });
                this.drillStack.push(table);
                this.drillContainer.append(table.node);
                table.node.querySelector('h2').focus({preventScroll: true});
                table.node.scrollIntoView({block: 'nearest'});
                table.loadLayout();
                parent.setFeedback('');
            } catch (error) {
                if (!request.signal.aborted) parent.setFeedback(error.message);
            }
        }

        setupMessage() {
            const form = this.dialog.querySelector('form');
            const submit = this.dialog.querySelector('[data-message-submit]');
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (this.messageBusy || !this.messageTable) return;
                const previewing = this.messageStep === 'setup';
                const data = new FormData(form);
                const audiences = data.getAll('audience');
                if (!audiences.length) return;
                this.messageBusy = true;
                this.setError('[data-message-error]', '');
                submit.disabled = true;
                form.querySelectorAll('[data-dismiss="modal"], [data-message-back]').forEach(button => { button.disabled = true; });
                const table = this.messageTable;
                try {
                    const payload = {
                        kind: table.meta.send_kind,
                        selection: table.meta.selection ?? 'records',
                        ids: [...table.selected],
                        filters: {...table.settings.filters},
                        audiences,
                    };
                    if (!previewing) {
                        payload.subject = data.get('subject');
                        payload.body = data.get('body');
                    }
                    const reply = await this.request(previewing ? this.config.previewUrl : this.config.sendUrl, 'POST', payload);
                    if (previewing) {
                        this.messagePreview = reply;
                        form.elements.namedItem('subject').value = reply.subject;
                        form.elements.namedItem('body').value = reply.body;
                        this.renderMessageStep('preview');
                    } else if (reply.sent > 0) {
                        table.selected.clear();
                        table.renderRows();
                        table.setFeedback(this.t('sent', {count: reply.sent}));
                        table.feedback.classList.remove('text-danger');
                        table.feedback.classList.add('rc-success', 'text-success');
                        this.messageBusy = false;
                        window.jQuery(this.dialog).modal('hide');
                    } else {
                        this.setError('[data-message-error]', this.t('no_recipients'));
                    }
                } catch (error) {
                    this.setError('[data-message-error]', error.message);
                } finally {
                    this.messageBusy = false;
                    form.querySelectorAll('[data-dismiss="modal"], [data-message-back]').forEach(button => { button.disabled = false; });
                    this.updateMessageSubmit();
                }
            });

            this.dialog.querySelector('[data-message-back]').addEventListener('click', () => this.renderMessageStep('setup'));
            form.addEventListener('input', event => {
                if (event.target.name === 'audience') this.updateMessageSubmit();
                if (['subject', 'body'].includes(event.target.name)) this.renderMessagePreview();
            });
            window.jQuery(this.dialog).on('hide.bs.modal', event => {
                if (this.messageBusy) event.preventDefault();
            });
            window.jQuery(this.dialog).on('hidden.bs.modal', () => {
                const table = this.messageTable;
                (table?.sendButton?.disabled ? table.node.querySelector('.rc-search') : table?.sendButton)?.focus();
            });
        }

        openMessage(table) {
            if (!table.selected.size) return;
            this.messageTable = table;
            this.messagePreview = null;
            this.dialog.querySelector('form').reset();
            this.dialog.querySelector('[data-message-count]').textContent = this.t(table.meta.send_kind === 'reminder' ? 'selected_teachers' : 'selected_records', {count: table.selected.size});
            this.renderMessageStep('setup');
            window.jQuery(this.dialog).modal('show');
        }

        renderMessageStep(step) {
            this.messageStep = step;
            const preview = step === 'preview';
            this.dialog.querySelector('[data-message-title]').textContent = preview
                ? this.t('preview_title') : this.config.strings.send_titles[this.messageTable.meta.send_kind];
            this.dialog.querySelector('[data-message-setup]').hidden = preview;
            this.dialog.querySelector('[data-message-preview]').hidden = !preview;
            this.dialog.querySelector('[data-message-back]').hidden = !preview;
            const form = this.dialog.querySelector('form');
            ['subject', 'body'].forEach(name => { form.elements.namedItem(name).disabled = !preview; });
            this.dialog.querySelector('[data-message-submit]').textContent = this.t(preview ? 'send' : 'preview_button');
            this.setError('[data-message-error]', '');
            if (preview) {
                this.renderMessagePreview();
                if (!this.messagePreview.count) this.setError('[data-message-error]', this.t('no_recipients'));
                form.elements.namedItem('subject').focus();
            }
            this.updateMessageSubmit();
        }

        renderMessagePreview() {
            const list = this.dialog.querySelector('[data-message-recipients]');
            const form = this.dialog.querySelector('form');
            const subject = form.elements.namedItem('subject').value;
            const body = form.elements.namedItem('body').value;
            const open = Array.from(list.children, item => item.open);
            const fragment = document.createDocumentFragment();
            this.messagePreview.messages.forEach((message, index) => {
                const preview = element('details', 'rc-message-recipient py-2');
                preview.open = open[index] ?? index === 0;
                preview.append(
                    element('summary', '', [message.student, ...message.recipients].filter(Boolean).join(' · ')),
                    element('strong', '', replaceTokens(subject, message.tokens)),
                    element('p', '', replaceTokens(body, message.tokens)),
                );
                fragment.append(preview);
            });
            const skipped = this.messagePreview.skipped ?? [];
            if (skipped.length) fragment.append(element('p', 'alert alert-info', this.t('skipped_recipients') + ' ' + skipped.join('، ')));
            list.replaceChildren(fragment);
        }

        updateMessageSubmit() {
            const available = this.messageStep === 'preview'
                ? this.messagePreview?.count : this.dialog.querySelector('input[name="audience"]:checked');
            this.dialog.querySelector('[data-message-submit]').disabled = this.messageBusy || !available;
        }
    }

    document.querySelectorAll('[data-reports-center]').forEach(root => {
        const config = JSON.parse(root.querySelector('[data-rc-config]').textContent);
        new ReportsCenter(root, config);
    });
})();
