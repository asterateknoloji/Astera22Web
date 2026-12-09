const AsteraVisualIvr = {
    document: { contexts: [] },
    graph: { nodes: [], edges: [] },
    projectId: 0,
    versionId: 0,
    versionNumber: 0,
    selectedContextKey: '',
    selectedId: '',
    connectFrom: '',
    inventory: { extensions: [], queues: [], audio: [], route_destinations: {}, http_endpoints: [], http_secret_refs: [], db_operations: [] },
    zoom: 1,
    variableDirtyCells: new Set(),
    persistedContextKeys: new Set(),
    dbIntegration: { connections: [], operations: [], runtime: {} },

    el(id) { return document.getElementById(id); },
    isDesigner() { return this.el('visualIvr')?.dataset.designerMode === '1'; },
    esc(value) {
        const span = document.createElement('span');
        span.textContent = String(value ?? '');
        return span.innerHTML;
    },
    node(id) { return this.graph.nodes.find((item) => item.id === id); },
    typeLabel(node) {
        if (node.type === 'route') return node.config.targetType === 'queue' ? 'Kuyruğa Yönlendir' : 'Dahiliye Yönlendir';
        return {
            start: 'Başlangıç', audio: 'Ses', dtmf: 'DTMF Menü', hangup: 'Kapat',
            read_dtmf: 'DTMF Oku (Read)', time_condition: 'Zaman Koşulu',
            set_variable: 'Değişken Ata (Set)', http_request: 'HTTP İsteği', db_query: 'Veritabanı Sorgusu',
            goto_context: 'Goto Context', gosub_context: 'Gosub Context', return: 'Return'
        }[node.type] || node.type;
    },
    newId(prefix) {
        return `${prefix}_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 7)}`;
    },
    starterContext(key = 'main', name = 'Main', role = 'entry') {
        return {
            key, name, sourceAlias: name, description: '', role, status: 'draft',
            entries: [{ key: 'primary', pattern: 's', priority: 1, startLabel: '',
                description: '', callerIdMatch: null, primary: true }],
            nodes: [
                { id: this.newId('start'), type: 'start', label: 'Başlangıç', x: 80, y: 100, config: {} },
                { id: this.newId('hangup'), type: 'hangup', label: 'Kapat', x: 360, y: 100, config: {} }
            ],
            edges: []
        };
    },
    starterDocument() { return { contexts: [this.starterContext()], variableDefinitions: [] }; },
    context() { return this.document.contexts.find((item) => item.key === this.selectedContextKey); },
    selectContext(key) {
        const context = this.document.contexts.find((item) => item.key === key);
        if (!context) return;
        if (!this.persistedContextKeys.has(key)) {
            return Astera.toast('Yeni context için önce değişmez bir sürüm kaydedin', true);
        }
        this.selectedContextKey = key;
        this.graph = context;
        this.selectedId = '';
        this.connectFrom = '';
        this.render();
    },
    openDesigner(key) {
        if (!this.projectId) return Astera.toast('Önce proje seçin', true);
        const context = this.document.contexts.find((item) => item.key === key);
        if (!context) return;
        sessionStorage.setItem(`astera-vivr-draft-${this.projectId}`, this.payload());
        const query = new URLSearchParams({
            p: 'visual_ivr_designer',
            project_id: String(this.projectId),
            version_id: String(this.versionId || ''),
            context_key: context.key
        });
        window.location.href = `index.php?${query.toString()}`;
    },
    switchModule(name) {
        document.querySelectorAll('[data-vivr-module]').forEach((button) =>
            button.classList.toggle('active', button.dataset.vivrModule === name));
        document.querySelectorAll('[data-vivr-view]').forEach((view) =>
            view.classList.toggle('active', view.dataset.vivrView === name));
        if (name === 'variables') this.renderVariables();
        if (name === 'macros') this.renderSubroutines();
        if (name === 'config') this.loadCatalog();
        if (name === 'integration') this.loadIntegration();
        if (name === 'asr') this.loadAsr();
    },
    variableDefinitions() {
        if (!Array.isArray(this.document.variableDefinitions)) this.document.variableDefinitions = [];
        return this.document.variableDefinitions;
    },
    variableKey(name, ignoredKey = '') {
        const base = String(name || 'variable').replace(/[^A-Za-z0-9_]+/g, '_')
            .replace(/^_+|_+$/g, '').slice(0, 58) || 'variable';
        const safe = /^[A-Za-z]/.test(base) ? base : `v_${base}`;
        let key = safe;
        let suffix = 2;
        const used = () => this.variableDefinitions().some((item) =>
            item.key !== ignoredKey && item.key.toLocaleLowerCase('tr') === key.toLocaleLowerCase('tr'));
        while (used()) key = `${safe.slice(0, 58)}_${suffix++}`;
        return key;
    },
    variableScopeLabel(item) {
        if (item.scope === 'local') return 'Local / Project';
        if (item.inheritance === 'single') return 'Inherited channel (_)';
        if (item.inheritance === 'recursive') return 'Recursive inherited (__)';
        return 'Channel';
    },
    variableDefaultLabel(item) {
        if (item.defaultKind === 'runtime') return 'Çalışma zamanında';
        if (item.defaultKind === 'env_secret') return `Secret: ${item.defaultValue || '—'}`;
        return item.defaultValue === '' ? 'Boş' : String(item.defaultValue ?? '');
    },
    blankVariable() {
        return { key: this.variableKey('variable'), name: '', type: 'string', defaultKind: 'literal',
            defaultValue: '', description: '', scope: 'channel', inheritance: 'none', sensitive: false };
    },
    variableScopeMode(item) {
        return item.scope === 'local' ? 'local' : (item.inheritance || 'none') === 'none' ? 'channel' : item.inheritance;
    },
    parseClipboardGrid(text) {
        const source = String(text || '').replace(/\r\n?/g, '\n');
        if (!source.trim()) return [];
        const rows = [[]];
        let cell = '', quoted = false;
        for (let index = 0; index < source.length; index += 1) {
            const char = source[index];
            if (char === '"' && quoted && source[index + 1] === '"') { cell += '"'; index += 1; }
            else if (char === '"') quoted = !quoted;
            else if (char === '\t' && !quoted) { rows.at(-1).push(cell); cell = ''; }
            else if (char === '\n' && !quoted) { rows.at(-1).push(cell); rows.push([]); cell = ''; }
            else cell += char;
        }
        rows.at(-1).push(cell);
        if (rows.at(-1).length === 1 && rows.at(-1)[0] === '') rows.pop();
        return rows;
    },
    addVariableRow(source = null) {
        if (!this.projectId) return Astera.toast('Önce proje seçin', true);
        const item = source ? JSON.parse(JSON.stringify(source)) : this.blankVariable();
        if (source) {
            item.name = `${source.name}Kopya`;
            item.key = this.variableKey(item.name);
        }
        this.variableDefinitions().push(item);
        const index = this.variableDefinitions().length - 1;
        this.variableDirtyCells.add(`${index}:name`);
        this.renderVariables();
        this.el('vivrVariableList')?.querySelector(`[data-variable-row="${index}"] [data-var-field="name"]`)?.focus();
    },
    validateVariableDraft(draft, ignoredIndex = -1) {
        const errors = [];
        const reserved = ['EXTEN', 'CONTEXT', 'PRIORITY', 'CHANNEL', 'UNIQUEID', 'LINKEDID', 'CALLERID', 'ANI', 'RDNIS', 'EPOCH', 'SYSTEMNAME', 'ASTERISK_VERSION'];
        if (!/^[A-Za-z][A-Za-z0-9_]{0,63}$/.test(draft.name)) errors.push('Değişken adı harfle başlamalı ve yalnız harf, rakam, alt çizgi içermelidir (en çok 64).');
        if (reserved.includes(draft.name.toUpperCase())) errors.push('Bu değişken adı Asterisk tarafından ayrılmıştır.');
        if (this.variableDefinitions().some((item, index) => index !== ignoredIndex && item.name.toLocaleLowerCase('tr') === draft.name.toLocaleLowerCase('tr'))) {
            errors.push('Aynı adda bir değişken zaten var.');
        }
        if (draft.description.length > 500) errors.push('Açıklama en çok 500 karakter olabilir.');
        if (draft.defaultKind === 'literal') {
            if (draft.sensitive) errors.push('Hassas değişkenlerde düz metin başlangıç değeri kullanılamaz.');
            if (draft.defaultValue.length > 1024 || /[\r\n\u0000]/.test(draft.defaultValue) || draft.defaultValue.includes('${')) {
                errors.push('Başlangıç değeri yeni satır, NUL veya ${...} ifadesi içeremez.');
            } else if (draft.type === 'number' && !/^-?(?:\d+|\d+\.\d+|\.\d+)$/.test(draft.defaultValue)) {
                errors.push('Number başlangıç değeri geçerli bir sayı olmalıdır.');
            } else if (draft.type === 'boolean' && !['true', 'false', '1', '0'].includes(draft.defaultValue.toLowerCase())) {
                errors.push('Boolean başlangıç değeri true, false, 1 veya 0 olmalıdır.');
            }
        }
        if (draft.defaultKind === 'env_secret' && !/^[A-Z][A-Z0-9_]{0,127}$/.test(draft.defaultValue)) {
            errors.push('Secret reference büyük harfle başlamalı ve yalnız A-Z, 0-9, alt çizgi içermelidir.');
        }
        if (draft.sensitive && !['env_secret', 'runtime'].includes(draft.defaultKind)) errors.push('Hassas değişken secret reference veya çalışma zamanı değeri kullanmalıdır.');
        if (!draft.sensitive && draft.defaultKind === 'env_secret') errors.push('Secret reference kullanmak için değişkeni hassas işaretleyin.');
        return errors;
    },
    updateVariableCell(index, field, value) {
        const item = this.variableDefinitions()[index];
        if (!item) return;
        const before = JSON.parse(JSON.stringify(item));
        if (field === 'scopeMode') {
            item.scope = value === 'local' ? 'local' : 'channel';
            item.inheritance = ['single', 'recursive'].includes(value) ? value : 'none';
        } else if (field === 'defaultKind') {
            item.defaultKind = value;
            item.sensitive = value === 'env_secret';
            item.defaultValue = value === 'runtime' ? null : (item.defaultValue ?? '');
        } else {
            item[field] = value;
            if (field === 'name' && !item.name) item.key = this.variableKey('variable');
        }
        this.variableDirtyCells.add(`${index}:${field}`);
        if (field === 'name' && before.name !== item.name) this.replaceVariableReferences(before, item);
        this.updateVariableDirtyState();
    },
    applyVariablePaste(startRow, startColumn, text) {
        const matrix = this.parseClipboardGrid(text);
        const fields = ['name', 'scopeMode', 'type', 'defaultValue', 'description'];
        matrix.forEach((cells, rowOffset) => {
            const rowIndex = startRow + rowOffset;
            while (this.variableDefinitions().length <= rowIndex) this.variableDefinitions().push(this.blankVariable());
            cells.forEach((rawValue, columnOffset) => {
                const field = fields[startColumn + columnOffset];
                if (!field) return;
                let value = String(rawValue).trim();
                if (field === 'scopeMode') {
                    const aliases = { channel: 'channel', local: 'local', single: 'single', recursive: 'recursive', '_': 'single', '__': 'recursive' };
                    value = aliases[value.toLowerCase()] || 'channel';
                } else if (field === 'type') {
                    value = ['string', 'number', 'boolean'].includes(value.toLowerCase()) ? value.toLowerCase() : 'string';
                } else if (field === 'defaultValue') {
                    const item = this.variableDefinitions()[rowIndex];
                    if (/^(runtime|çalışma zamanında)$/i.test(value)) {
                        this.updateVariableCell(rowIndex, 'defaultKind', 'runtime');
                        return;
                    }
                    if (/^secret\s*:/i.test(value)) {
                        this.updateVariableCell(rowIndex, 'defaultKind', 'env_secret');
                        value = value.replace(/^secret\s*:\s*/i, '');
                    }
                }
                this.updateVariableCell(rowIndex, field, value);
                if (field === 'name') this.variableDefinitions()[rowIndex].key = this.variableKey(value, this.variableDefinitions()[rowIndex].key);
            });
        });
        this.renderVariables();
    },
    updateVariableDirtyState() {
        const state = this.el('vivrVariableDirtyState');
        if (!state) return;
        const count = new Set([...this.variableDirtyCells].map((key) => key.split(':')[0])).size;
        state.textContent = count ? `${count} satırda kaydedilmemiş değişiklik` : 'Değişiklik yok';
        state.classList.toggle('dirty', count > 0);
    },
    replaceVariableReferences(before, after) {
        if (!before) return;
        this.document.contexts.forEach((context) => (context.nodes || []).forEach((node) => {
            const config = node.config || {};
            if (node.type === 'set_variable') {
                if (config.definitionRef === before.key) Object.assign(config, { definitionRef: after.key, targetName: after.name, valueType: after.type, scope: after.scope, inheritance: after.inheritance });
                (config.operands || []).forEach((operand) => { if (operand.type === 'existing_variable' && operand.name === before.name) operand.name = after.name; });
            }
            if (node.type === 'http_request') {
                (config.parameters || []).forEach((parameter) => { if (parameter.sourceType === 'variable' && parameter.value === before.name) parameter.value = after.name; });
                if (config.output?.definitionRef === before.key) Object.assign(config.output, { definitionRef: after.key, name: after.name, valueType: after.type, scope: after.scope, inheritance: after.inheritance });
                if (typeof config.path === 'string') config.path = config.path.replaceAll(`\${${before.name}}`, `\${${after.name}}`);
            }
            if (node.type === 'read_dtmf' && config.definitionRef === before.key) {
                Object.assign(config, { definitionRef: after.key, variableName: after.name });
            }
        }));
    },
    variableUsages(definition) {
        const usages = [];
        const add = (context, node, detail) => usages.push(`${context.name || context.key} / ${node.label || node.id}: ${detail}`);
        this.document.contexts.forEach((context) => (context.nodes || []).forEach((node) => {
            const config = node.config || {};
            if (config.definitionRef === definition.key) add(context, node, 'Set hedefi');
            (config.operands || []).forEach((operand) => {
                if (operand.type === 'existing_variable' && operand.name === definition.name) add(context, node, 'Mevcut Değişken kaynağı');
            });
            if (config.output?.definitionRef === definition.key || config.output?.name === definition.name) add(context, node, 'HTTP çıktı değişkeni');
            if (node.type === 'read_dtmf' && config.definitionRef === definition.key) add(context, node, 'Read hedefi');
            (config.parameters || []).forEach((parameter) => {
                if (parameter.sourceType === 'variable' && parameter.value === definition.name) add(context, node, `HTTP parametresi: ${parameter.name || 'adsız'}`);
            });
            const serialized = JSON.stringify(config);
            if (serialized.includes(`\${${definition.name}}`)) add(context, node, 'URL/ifade şablonu');
        }));
        return [...new Set(usages)];
    },
    deleteVariable(index) {
        const definition = this.variableDefinitions()[index];
        if (!definition) return;
        const usages = this.variableUsages(definition);
        if (usages.length) {
            this.showResult('Değişken silinemedi', `${definition.name} şu yerlerde kullanılıyor:\n\n• ${usages.join('\n• ')}\n\nÖnce bu kullanımları başka bir değişkene taşıyın.`);
            return Astera.toast('Kullanılan değişken silinemez', true);
        }
        if (!confirm(`${definition.name} tanımı silinsin mi? Değişiklik yeni sürüm kaydedilince kalıcı olur.`)) return;
        this.variableDefinitions().splice(index, 1);
        this.variableDirtyCells = new Set(['document:delete']);
        this.renderVariables();
        Astera.toast('Değişken çalışma kopyasından silindi; yeni sürüm kaydedin');
    },
    variableErrorMap(item, index) {
        const map = { name: [], defaultValue: [], description: [] };
        this.validateVariableDraft(item, index).forEach((error) => {
            if (error.startsWith('Açıklama')) map.description.push(error);
            else if (error.includes('başlangıç') || error.includes('Secret') || error.includes('Hassas')) map.defaultValue.push(error);
            else map.name.push(error);
        });
        return map;
    },
    refreshVariableRowValidation(index) {
        const row = this.el('vivrVariableList')?.querySelector(`[data-variable-row="${index}"]`);
        const item = this.variableDefinitions()[index];
        if (!row || !item) return;
        const errors = this.variableErrorMap(item, index);
        const all = Object.values(errors).flat();
        row.classList.toggle('invalid', all.length > 0);
        row.classList.toggle('dirty', [...this.variableDirtyCells].some((key) => key.startsWith(`${index}:`)));
        Object.entries(errors).forEach(([field, messages]) => {
            const box = row.querySelector(`[data-error-for="${field}"]`);
            if (box) box.textContent = messages.join(' ');
            box?.closest('.visual-ivr-grid-cell')?.classList.toggle('cell-invalid', messages.length > 0);
        });
    },
    renderVariables() {
        const list = this.el('vivrVariableList');
        if (!list) return;
        const rows = this.variableDefinitions();
        const option = (value, current, label = value) => `<option value="${value}" ${value === current ? 'selected' : ''}>${label}</option>`;
        list.innerHTML = `<div class="visual-ivr-table-wrap"><table class="visual-ivr-table visual-ivr-variable-grid">
            <thead><tr><th class="visual-ivr-row-number">#</th><th>Variable Name</th><th>Scope / Type</th><th>Data Type</th><th>Initial Value / Secret Ref</th><th>Description</th><th>Actions</th></tr></thead>
            <tbody>${rows.map((item, index) => {
                const errors = this.variableErrorMap(item, index);
                const dirty = [...this.variableDirtyCells].some((key) => key.startsWith(`${index}:`));
                const kind = item.defaultKind || 'literal';
                return `<tr class="visual-ivr-grid-row${dirty ? ' dirty' : ''}${Object.values(errors).flat().length ? ' invalid' : ''}" data-variable-row="${index}">
                <td class="visual-ivr-row-number">${index + 1}</td>
                <td class="visual-ivr-grid-cell${errors.name.length ? ' cell-invalid' : ''}"><input data-var-field="name" data-grid-col="0" maxlength="64" value="${this.esc(item.name)}" aria-label="Variable Name"><small class="visual-ivr-cell-error" data-error-for="name">${this.esc(errors.name.join(' '))}</small></td>
                <td class="visual-ivr-grid-cell"><select data-var-field="scopeMode" data-grid-col="1" aria-label="Scope / Type">${option('channel', this.variableScopeMode(item), 'Channel')}${option('single', this.variableScopeMode(item), 'Inherited (_)')}${option('recursive', this.variableScopeMode(item), 'Recursive (__)')}${option('local', this.variableScopeMode(item), 'Local / Project')}</select></td>
                <td class="visual-ivr-grid-cell"><select data-var-field="type" data-grid-col="2" aria-label="Data Type">${option('string', item.type, 'String')}${option('number', item.type, 'Number')}${option('boolean', item.type, 'Boolean')}</select></td>
                <td class="visual-ivr-grid-cell${errors.defaultValue.length ? ' cell-invalid' : ''}"><select class="visual-ivr-secret-kind" data-var-field="defaultKind" data-grid-col="3" aria-label="Initial value type">${option('literal', kind, 'Literal')}${option('env_secret', kind, 'Secret reference')}${option('runtime', kind, 'Runtime')}</select><input data-var-field="defaultValue" data-grid-col="3" maxlength="1024" value="${this.esc(item.defaultValue ?? '')}" placeholder="${kind === 'env_secret' ? 'SECRET_REF' : 'Başlangıç değeri'}" ${kind === 'runtime' ? 'disabled' : ''} aria-label="Initial Value / Secret Ref"><small class="visual-ivr-cell-error" data-error-for="defaultValue">${this.esc(errors.defaultValue.join(' '))}</small></td>
                <td class="visual-ivr-grid-cell${errors.description.length ? ' cell-invalid' : ''}"><input data-var-field="description" data-grid-col="4" maxlength="500" value="${this.esc(item.description || '')}" aria-label="Description"><small class="visual-ivr-cell-error" data-error-for="description">${this.esc(errors.description.join(' '))}</small></td>
                <td><div class="visual-ivr-card-actions"><button class="btn sm" type="button" data-variable-copy="${index}" title="Satırı kopyala">Kopyala</button><button class="btn sm danger" type="button" data-variable-delete="${index}">Sil</button></div></td>
            </tr>`;
            }).join('')}</tbody></table></div>`;
        list.querySelectorAll('[data-var-field]').forEach((field) => {
            const rowIndex = Number(field.closest('[data-variable-row]').dataset.variableRow);
            const apply = () => {
                this.updateVariableCell(rowIndex, field.dataset.varField, field.value);
                field.closest('.visual-ivr-grid-cell')?.classList.add('cell-dirty');
                this.refreshVariableRowValidation(rowIndex);
            };
            field.addEventListener(field.tagName === 'SELECT' ? 'change' : 'input', apply);
            if (field.tagName === 'SELECT') field.addEventListener('change', () => this.renderVariables(), { once: true });
            field.addEventListener('paste', (event) => {
                const text = event.clipboardData?.getData('text/plain') || '';
                if (!text.includes('\t') && !/[\r\n]/.test(text)) return;
                event.preventDefault();
                this.applyVariablePaste(rowIndex, Number(field.dataset.gridCol), text);
            });
            field.addEventListener('keydown', (event) => {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                const editable = [...list.querySelectorAll('[data-var-field]:not([disabled])')];
                editable[Math.min(editable.length - 1, Math.max(0, editable.indexOf(field) + (event.shiftKey ? -1 : 1)))]?.focus();
            });
        });
        list.querySelectorAll('[data-variable-copy]').forEach((button) => button.onclick = () => this.addVariableRow(rows[Number(button.dataset.variableCopy)]));
        list.querySelectorAll('[data-variable-delete]').forEach((button) => button.onclick = () => this.deleteVariable(Number(button.dataset.variableDelete)));
        this.updateVariableDirtyState();
    },
    renderSubroutines() {
        const list = this.el('vivrSubroutineList');
        if (!list) return;
        const rows = this.document.contexts.filter((context) => context.role === 'subroutine');
        list.innerHTML = rows.length ? rows.map((context) => `<article class="visual-ivr-data-card">
            <div><strong>${this.esc(context.name)}</strong><small>${this.esc(context.sourceAlias)} · ${this.esc(context.status)}</small><p>${context.nodes.length} düğüm · Gosub hedefi</p></div>
            <button class="btn sm" data-open-subroutine="${this.esc(context.key)}">Grafikte aç</button>
        </article>`).join('') : '<div class="visual-ivr-empty-state"><strong>Alt yordam yok</strong><p>Gosub hedefi olan ve Return ile sonuçlanan context oluşturun.</p></div>';
        list.querySelectorAll('[data-open-subroutine]').forEach((button) => button.onclick = () => {
            this.selectContext(button.dataset.openSubroutine);
            this.switchModule('contexts');
        });
    },
    async loadCatalog() {
        try {
            const response = await Astera.post('visual_ivr_catalog');
            this.catalog = response.catalog;
            this.renderCatalog();
        } catch (error) { Astera.toast(error.message, true); }
    },
    renderCatalog() {
        const catalog = this.catalog || {};
        const query = String(this.el('vivrCatalogSearch')?.value || '').toLocaleLowerCase('tr');
        const categories = [
            ['extensions', 'Dahililer / PJSIP'], ['queues', 'Kuyruklar'], ['recordings', 'Kayıtlar / Sesler'],
            ['trunks', 'Trunklar (gizli bilgi yok)'], ['ring_groups', 'Ring Grupları'],
            ['time_conditions', 'Zaman Koşulları'], ['inbound_routes', 'Gelen Rotalar'],
            ['generated_contexts', 'Üretilen Context’ler']
        ];
        const revision = catalog.revision || {};
        this.el('vivrCatalogStatus').textContent = `Kaynak: normalize PBX modeli · ${Number(revision.entity_count || 0)} kayıt · rev ${String(revision.token || '').slice(0, 12)} · ${revision.updated_at || 'henüz güncellenmedi'}`;
        this.el('vivrCatalog').innerHTML = categories.map(([key, label]) => {
            const rows = (catalog[key] || []).filter((row) => !query || JSON.stringify(row).toLocaleLowerCase('tr').includes(query));
            return `<section><h3>${this.esc(label)} <small>${rows.length}</small></h3>${rows.length ? rows.map((row) =>
                `<div class="visual-ivr-catalog-row"><strong>${this.esc(row.name || row.exten || row.id)}</strong><code>${this.esc(row.exten || row.did || row.id)}</code></div>`
            ).join('') : '<p class="muted">Kayıt yok.</p>'}</section>`;
        }).join('');
    },
    async loadIntegration() {
        try {
            const response = await Astera.post('visual_ivr_integration_catalog');
            const data = response.integration;
            this.el('vivrIntegrationStatus').textContent = data.runtime.available && data.runtime.configured
                ? 'HTTP runtime kullanılabilir (.87 sunucu tarafı AGI).'
                : 'HTTP runtime yapılandırılmadı veya kullanılamıyor; operasyonlar preview-only kalır.';
            this.el('vivrIntegrationList').innerHTML = data.endpoints.length ? data.endpoints.map((endpoint) =>
                `<article class="visual-ivr-data-card"><div><strong>${this.esc(endpoint.name)}</strong><small>${this.esc(endpoint.key)} · ${endpoint.operation_count} operasyon</small><p><code>${this.esc(endpoint.url)}</code></p></div><span>${endpoint.enabled ? 'Etkin' : 'Devre dışı'}</span></article>`
            ).join('') : '<div class="visual-ivr-empty-state"><strong>Endpoint yok</strong><p>Entegrasyon sunucusu aliası yapılandırılmadı. Secret değerleri yalnız referans olarak tutulur.</p></div>';
        } catch (error) { Astera.toast(error.message, true); }
        try {
            const response = await Astera.post('visual_ivr_db_catalog');
            this.dbIntegration = response.database;
            this.renderDbIntegration();
        } catch (error) {
            if (this.el('vivrDbIntegrationList')) {
                this.el('vivrDbIntegrationList').innerHTML = `<div class="visual-ivr-empty-state"><strong>DB yönetimi yetki gerektirir</strong><p>${this.esc(error.message)}</p></div>`;
            }
        }
    },
    renderDbIntegration() {
        const root = this.el('vivrDbIntegrationList');
        if (!root) return;
        const data = this.dbIntegration;
        const drivers = (data.drivers || []).map((driver) =>
            `<span class="${driver.available ? '' : 'muted'}">${this.esc(driver.label)}: ${driver.available ? 'kullanılabilir' : this.esc(driver.install_requirement)}</span>`
        ).join(' · ');
        const connections = (data.connections || []).map((item) =>
            `<article class="visual-ivr-data-card"><div><strong>${this.esc(item.display_name)}</strong><small>${this.esc(item.connection_key)} · ${this.esc(item.driver)} · ${Number(item.operation_count)} operasyon</small><p><code>${item.driver === 'odbc' ? `DSN=${this.esc(item.dsn_name)}` : `${this.esc(item.host)}:${Number(item.port)}/${this.esc(item.database_name)}`}</code> · kullanıcı/parola: secret ref</p></div><div class="visual-ivr-card-actions"><button class="btn sm" data-db-test="${Number(item.connection_id)}">Test</button><button class="btn sm" data-db-edit="${Number(item.connection_id)}">Düzenle</button><button class="btn sm danger" data-db-disable="${Number(item.connection_id)}">${item.enabled ? 'Devre dışı bırak' : 'Devre dışı'}</button></div></article>`
        ).join('');
        const operations = (data.operations || []).filter((item) => item.enabled).map((item) =>
            `<article class="visual-ivr-data-card"><div><strong>${this.esc(item.display_name)}</strong><small>${this.esc(item.operation_key)} · r${Number(item.revision)} · ${this.esc(item.operation_kind)}</small><p><code>${this.esc(item.connection_name)}</code> · ${item.parameters.length} parametre · ${item.outputs.length} çıktı</p></div><div class="visual-ivr-card-actions"><button class="btn sm" data-db-operation-edit="${Number(item.operation_id)}">Yeni revizyon</button><button class="btn sm danger" data-db-operation-disable="${Number(item.operation_id)}">Devre dışı bırak</button></div></article>`
        ).join('');
        root.innerHTML = `<p class="visual-ivr-module-notice">${drivers}</p><h3>DB Connections</h3>${connections || '<p class="muted">Bağlantı profili yok.</p>'}<h3>DB Operations</h3>${operations || '<p class="muted">Kayıtlı operasyon yok.</p>'}`;
        root.querySelectorAll('[data-db-test]').forEach((button) => button.onclick = () => this.testDbConnection(Number(button.dataset.dbTest)));
        root.querySelectorAll('[data-db-edit]').forEach((button) => button.onclick = () => this.editDbConnection(Number(button.dataset.dbEdit)));
        root.querySelectorAll('[data-db-disable]').forEach((button) => button.onclick = () => this.disableDbConnection(Number(button.dataset.dbDisable)));
        root.querySelectorAll('[data-db-operation-edit]').forEach((button) => button.onclick = () => this.editDbOperation(Number(button.dataset.dbOperationEdit)));
        root.querySelectorAll('[data-db-operation-disable]').forEach((button) => button.onclick = async () => {
            if (!confirm('Bu DB operasyonu yeni sürümlerde kullanılamaz olacak. Devam edilsin mi?')) return;
            try {
                await Astera.post('visual_ivr_db_operation_disable', { operation_id: Number(button.dataset.dbOperationDisable) });
                await this.loadIntegration();
            } catch (error) { Astera.toast(error.message, true); }
        });
    },
    editDbConnection(id = 0) {
        const current = (this.dbIntegration.connections || []).find((item) => Number(item.connection_id) === id) || {};
        const dialog = this.el('vivrDbConnectionDialog');
        const form = this.el('vivrDbConnectionForm');
        const drivers = this.dbIntegration.drivers || [];
        form.reset();
        form.elements.connection_id.value = id ? String(id) : '';
        form.elements.connection_key.value = current.connection_key || '';
        form.elements.display_name.value = current.display_name || '';
        form.elements.host.value = current.host || '';
        form.elements.database_name.value = current.database_name || '';
        form.elements.schema_name.value = current.schema_name || '';
        form.elements.dsn_name.value = current.dsn_name || '';
        form.elements.tls_mode.value = current.tls_mode || 'require';
        form.elements.tls_ca_provider_ref.value = current.tls_ca_provider_ref || '';
        form.elements.username_provider_ref.value = current.username_provider_ref || '';
        form.elements.password_provider_ref.value = current.password_provider_ref || '';
        form.elements.allow_private.checked = Boolean(current.allow_private);
        form.elements.driver.innerHTML = drivers.map((driver) =>
            `<option value="${this.esc(driver.key)}" ${driver.available ? '' : 'disabled'}>${this.esc(driver.label)}${driver.available ? '' : ` · ${this.esc(driver.install_requirement)}`}</option>`
        ).join('');
        form.elements.driver.value = current.driver || drivers.find((driver) => driver.available)?.key || '';
        this.updateDbDriverFields(current.port);
        dialog.showModal();
    },
    updateDbDriverFields(port = null) {
        const form = this.el('vivrDbConnectionForm');
        const driver = (this.dbIntegration.drivers || []).find((item) => item.key === form.elements.driver.value);
        const odbc = driver?.key === 'odbc';
        this.el('vivrDbNetworkFields').hidden = odbc;
        this.el('vivrDbDsnField').hidden = !odbc;
        this.el('vivrDbTlsField').hidden = odbc;
        form.elements.port.value = odbc ? '' : String(port || driver?.default_port || '');
        this.el('vivrDbDriverCapability').textContent = driver
            ? `${driver.available ? 'Kullanılabilir' : driver.install_requirement} · salt-okunur: ${driver.capabilities.read_only_session ? 'session + SQL' : driver.capabilities.read_only_requirement || 'SQL allowlist'} · TLS: ${driver.capabilities.tls}`
            : '';
    },
    async saveDbConnection() {
        const form = this.el('vivrDbConnectionForm');
        const data = Object.fromEntries(new FormData(form).entries());
        data.allow_private = form.elements.allow_private.checked ? '1' : '';
        data.enabled = '1';
        try {
            await Astera.post('visual_ivr_db_connection_save', data);
            this.el('vivrDbConnectionDialog').close();
            await this.loadIntegration();
        } catch (error) { Astera.toast(error.message, true); }
    },
    async disableDbConnection(id) {
        const item = (this.dbIntegration.connections || []).find((row) => Number(row.connection_id) === id);
        if (!item?.enabled || !confirm(`${item.display_name} devre dışı bırakılsın mı?`)) return;
        try {
            await Astera.post('visual_ivr_db_connection_save', { ...item, enabled: '', allow_private: item.allow_private ? '1' : '' });
            await this.loadIntegration();
        } catch (error) { Astera.toast(error.message, true); }
    },
    async testDbConnection(id) {
        try {
            const response = await Astera.post('visual_ivr_db_connection_test', { connection_id: id });
            const errors = {
                driver_unavailable: 'driver kullanılamıyor',
                authentication_failed: 'kimlik doğrulama başarısız',
                network_failure: 'ağ/erişim başarısız',
                connection_failed: 'bağlantı başarısız'
            };
            Astera.toast(
                `DB bağlantısı ${response.result.status === 'success' ? 'başarılı' : (errors[response.result.error] || 'başarısız')} · ${Number(response.result.latency_ms)} ms`,
                response.result.status !== 'success'
            );
        } catch (error) { Astera.toast(error.message, true); }
    },
    async editDbOperation(id = 0) {
        const current = (this.dbIntegration.operations || []).find((item) => Number(item.operation_id) === id) || {};
        const operation_key = prompt('Operasyon aliası:', current.operation_key || 'customer_lookup');
        if (!operation_key) return;
        const display_name = prompt('Görünen ad:', current.display_name || operation_key);
        const connection_key = prompt('Bağlantı aliası:', current.connection_key || this.dbIntegration.connections?.find((item) => item.enabled)?.connection_key || '');
        const operation_kind = prompt('Tür (select_one/select_value):', current.operation_kind || 'select_one');
        const sql_statement = prompt('Tek, parametreli SELECT (:name placeholder):', current.sql_statement || 'SELECT value FROM table_name WHERE id = :id');
        const parameters = prompt('Parametre JSON:', JSON.stringify((current.parameters || []).map((item) => ({ name: item.parameter_name, type: item.value_type, required: item.required, maxLength: item.max_length }))));
        const outputs = prompt('Çıktı JSON:', JSON.stringify((current.outputs || []).map((item) => ({ field: item.field_name, type: item.value_type, required: item.required }))));
        if ([display_name, connection_key, operation_kind, sql_statement, parameters, outputs].some((value) => value === null)) return;
        try {
            await Astera.post('visual_ivr_db_operation_save', {
                operation_key, display_name, connection_key, operation_kind, sql_statement,
                timeout_ms: current.timeout_ms || 3000,
                max_output_bytes: current.max_output_bytes || 4096,
                parameters, outputs
            });
            await this.loadIntegration();
        } catch (error) { Astera.toast(error.message, true); }
    },
    async loadAsr() {
        try {
            const response = await Astera.post('visual_ivr_asr_catalog');
            this.el('vivrAsrState').querySelector('p').textContent = response.asr.message;
        } catch (error) { Astera.toast(error.message, true); }
    },
    async init() {
        if (!this.el('visualIvr')) return;
        this.bind();
        await this.refreshProjects();
        if (this.isDesigner()) {
            const root = this.el('visualIvr');
            const projectId = Number(root.dataset.projectId || 0);
            const versionId = Number(root.dataset.versionId || 0);
            if (!projectId || !root.dataset.contextKey) {
                Astera.toast('Designer bağlantısı eksik veya geçersiz', true);
                return;
            }
            this.el('vivrProject').value = String(projectId);
            await this.openProject(projectId, versionId);
        }
    },
    bind() {
        document.querySelectorAll('[data-vivr-module]').forEach((button) =>
            button.onclick = () => this.switchModule(button.dataset.vivrModule));
        if (this.el('vivrAddVariable')) this.el('vivrAddVariable').onclick = () => this.addVariableRow();
        if (this.el('vivrSaveVariables')) this.el('vivrSaveVariables').onclick = () => this.save();
        if (this.el('vivrPasteVariables')) this.el('vivrPasteVariables').onclick = async () => {
            if (!this.projectId) return Astera.toast('Önce proje seçin', true);
            try {
                const text = await navigator.clipboard.readText();
                this.applyVariablePaste(this.variableDefinitions().length, 0, text);
            } catch (error) {
                this.renderVariables();
                this.el('vivrVariableList')?.querySelector('[data-var-field]')?.focus();
                Astera.toast('Panoya erişilemedi; bir hücre seçip Ctrl+V kullanın', true);
            }
        };
        if (this.el('vivrAddSubroutine')) this.el('vivrAddSubroutine').onclick = () => {
            if (!this.projectId) return Astera.toast('Önce proje seçin', true);
            const name = prompt('Alt yordam adı:');
            if (!name) return;
            const context = this.starterContext(this.contextKey(name), name.trim(), 'subroutine');
            context.nodes[1] = { id: this.newId('return'), type: 'return', label: 'Geri dön', x: 360, y: 100, config: {} };
            this.document.contexts.push(context);
            this.selectContext(context.key);
            this.switchModule('contexts');
        };
        if (this.el('vivrRefreshCatalog')) this.el('vivrRefreshCatalog').onclick = () => this.loadCatalog();
        if (this.el('vivrCatalogSearch')) this.el('vivrCatalogSearch').oninput = () => this.renderCatalog();
        if (this.el('vivrRefreshIntegration')) this.el('vivrRefreshIntegration').onclick = () => this.loadIntegration();
        if (this.el('vivrAddDbConnection')) this.el('vivrAddDbConnection').onclick = () => this.editDbConnection();
        if (this.el('vivrAddDbOperation')) this.el('vivrAddDbOperation').onclick = () => this.editDbOperation();
        if (this.el('vivrDbDriver')) this.el('vivrDbDriver').onchange = () => this.updateDbDriverFields();
        if (this.el('vivrSaveDbConnection')) this.el('vivrSaveDbConnection').onclick = () => this.saveDbConnection();
        if (this.el('vivrNewProject')) this.el('vivrNewProject').onclick = () => this.createProject();
        if (this.el('vivrNewContext')) this.el('vivrNewContext').onclick = () => this.createContext();
        if (this.el('vivrRenameContext')) this.el('vivrRenameContext').onclick = () => this.renameContext();
        if (this.el('vivrDuplicateContext')) this.el('vivrDuplicateContext').onclick = () => this.duplicateContext();
        if (this.el('vivrDeleteContext')) this.el('vivrDeleteContext').onclick = () => this.deleteContext();
        this.el('vivrProject').onchange = (event) => this.openProject(Number(event.target.value));
        this.el('vivrVersion').onchange = (event) => this.openProject(this.projectId, Number(event.target.value));
        this.el('vivrSave').onclick = () => this.save();
        this.el('vivrValidate').onclick = () => this.validate();
        this.el('vivrPreview').onclick = () => this.preview();
        this.el('vivrPublish').onclick = () => this.publish();
        this.el('vivrResultClose').onclick = () => { this.el('vivrResult').hidden = true; };
        if (this.el('vivrZoomIn')) this.el('vivrZoomIn').onclick = () => this.setZoom(this.zoom + .1);
        if (this.el('vivrZoomOut')) this.el('vivrZoomOut').onclick = () => this.setZoom(this.zoom - .1);
        if (this.el('vivrZoomReset')) this.el('vivrZoomReset').onclick = () => this.setZoom(1);
        document.querySelectorAll('[data-node-type]').forEach((button) => {
            button.ondragstart = (event) => event.dataTransfer.setData('text/astera-node', button.dataset.nodeType);
            button.ondblclick = () => this.addNode(button.dataset.nodeType, 260, 160);
        });
        const canvas = this.el('vivrCanvas');
        if (this.isDesigner()) {
            window.addEventListener('beforeunload', () => {
                if (this.projectId) sessionStorage.setItem(`astera-vivr-draft-${this.projectId}`, this.payload());
            });
        }
        if (!canvas) return;
        canvas.ondragover = (event) => event.preventDefault();
        canvas.ondrop = (event) => {
            event.preventDefault();
            const type = event.dataTransfer.getData('text/astera-node');
            if (!type || !this.projectId) return;
            const rect = canvas.getBoundingClientRect();
            this.addNode(type, (event.clientX - rect.left) / this.zoom, (event.clientY - rect.top) / this.zoom);
        };
    },
    async refreshProjects(selectId = 0) {
        try {
            const response = await Astera.post('visual_ivr_projects');
            this.inventory = response.inventory;
            const select = this.el('vivrProject');
            select.innerHTML = '<option value="">Proje seçin</option>' + response.projects.map((project) =>
                `<option value="${project.project_id}">${this.esc(project.project_name)}${project.latest_version ? ` (v${project.latest_version})` : ''}</option>`
            ).join('');
            if (selectId) {
                select.value = String(selectId);
                await this.openProject(selectId);
            }
        } catch (error) { Astera.toast(error.message, true); }
    },
    async createProject() {
        const name = prompt('Yeni Visual IVR proje adı:');
        if (!name) return;
        try {
            const response = await Astera.post('visual_ivr_project_create', { name });
            await this.refreshProjects(Number(response.project.project_id));
        } catch (error) { Astera.toast(error.message, true); }
    },
    async openProject(projectId, versionId = 0) {
        if (!projectId) {
            this.projectId = 0;
            this.document = { contexts: [] };
            this.graph = { nodes: [], edges: [] };
            this.render();
            return;
        }
        try {
            const response = await Astera.post('visual_ivr_open', {
                project_id: projectId,
                version_id: versionId || '',
                context_key: this.isDesigner() ? this.el('visualIvr').dataset.contextKey : ''
            });
            this.projectId = projectId;
            this.inventory = response.inventory;
            this.document = response.document?.document || this.starterDocument();
            this.persistedContextKeys = new Set(response.document
                ? (this.document.contexts || []).map((context) => context.key) : []);
            const draft = sessionStorage.getItem(`astera-vivr-draft-${projectId}`);
            if (draft) {
                try {
                    const parsed = JSON.parse(draft);
                    if (Array.isArray(parsed.contexts)) this.document = parsed;
                } catch (error) { sessionStorage.removeItem(`astera-vivr-draft-${projectId}`); }
            }
            if (!Array.isArray(this.document.variableDefinitions)) this.document.variableDefinitions = [];
            this.versionNumber = Number(response.document?.version?.version_number || 0);
            this.versionId = Number(response.document?.version?.version_id || 0);
            const requestedKey = this.isDesigner() ? this.el('visualIvr').dataset.contextKey : '';
            const requestedContext = requestedKey
                ? this.document.contexts.find((context) => context.key === requestedKey) : null;
            if (requestedKey && !requestedContext) throw new Error('Context bu tenant/proje sürümünde bulunamadı');
            this.selectedContextKey = requestedContext?.key || this.document.contexts[0]?.key || '';
            this.graph = requestedContext || this.document.contexts[0] || { nodes: [], edges: [] };
            this.selectedId = '';
            this.connectFrom = '';
            this.variableDirtyCells.clear();
            this.renderVersions(response.versions, Number(response.document?.version?.version_id || 0));
            if (this.isDesigner()) {
                this.el('vivrDesignerProject').textContent = response.document?.version?.project_name || 'Visual IVR';
                this.el('vivrDesignerContext').textContent = this.graph.name || this.selectedContextKey;
            }
            this.render();
        } catch (error) { Astera.toast(error.message, true); }
    },
    renderVersions(versions, selectedVersionId) {
        this.el('vivrVersion').innerHTML = '<option value="">Son sürüm / yeni çalışma</option>' + versions.map((version) =>
            `<option value="${version.version_id}" ${Number(version.version_id) === selectedVersionId ? 'selected' : ''}>v${version.version_number} — ${this.esc(version.title || 'Adsız sürüm')}</option>`
        ).join('');
        if (!this.el('vivrHistory')) return;
        this.el('vivrHistory').innerHTML = versions.length ? versions.map((version) =>
            `<button type="button" class="btn sm" data-version="${version.version_id}">v${version.version_number} · ${this.esc(version.title || 'Adsız sürüm')}</button>`
        ).join('') : '<span class="muted">Henüz sürüm yok.</span>';
        this.el('vivrHistory').querySelectorAll('[data-version]').forEach((button) => {
            button.onclick = () => this.openProject(this.projectId, Number(button.dataset.version));
        });
    },
    contextKey(name) {
        const base = String(name || 'context').normalize('NFKD').replace(/[^\w-]+/g, '-')
            .replace(/^-+|-+$/g, '').slice(0, 48) || 'context';
        let key = base;
        let suffix = 2;
        while (this.document.contexts.some((item) => item.key === key)) key = `${base.slice(0, 54)}-${suffix++}`;
        return key;
    },
    createContext() {
        if (!this.projectId) return Astera.toast('Önce proje seçin', true);
        const name = prompt('Context adı:');
        if (!name) return;
        const role = prompt('Rol: standard veya subroutine', 'standard');
        if (!['standard', 'subroutine'].includes(role)) return Astera.toast('Context rolü geçersiz', true);
        const pattern = prompt('Giriş extension pattern (örn. _02129313460, _X., s):', 's');
        if (pattern === null || !this.validExtensionPattern(pattern)) {
            return Astera.toast('Extension pattern geçersiz', true);
        }
        const context = this.starterContext(this.contextKey(name), name.trim(), role);
        context.sourceAlias = name.trim();
        context.entries[0].pattern = pattern;
        this.document.contexts.push(context);
        this.selectedContextKey = context.key;
        this.graph = context;
        this.render();
    },
    validExtensionPattern(value) {
        if (['s', 'i', 't', 'h'].includes(value)) return true;
        if (/^[0-9*#]+$/.test(value)) return true;
        return /^_(?=.+)(?:[0-9XNZ*#]|(?:\[(?:[0-9]|[0-9]-[0-9])+\]))*[.!]?$/.test(value);
    },
    renameContext() {
        const context = this.context();
        if (!context) return;
        const name = prompt('Context görünen adı:', context.name);
        if (!name) return;
        context.name = name.trim();
        const alias = prompt('Kaynak alias:', context.sourceAlias || context.name);
        if (alias !== null && alias.trim()) context.sourceAlias = alias.trim();
        const description = prompt('Açıklama:', context.description || '');
        if (description !== null) context.description = description.trim();
        const primary = (context.entries || []).find((entry) => entry.primary)
            || { key: 'primary', pattern: 's', primary: true };
        const pattern = prompt('Birincil giriş extension pattern:', primary.pattern || 's');
        if (pattern !== null) {
            if (!this.validExtensionPattern(pattern)) return Astera.toast('Extension pattern geçersiz', true);
            primary.pattern = pattern;
            if (!Array.isArray(context.entries) || !context.entries.length) context.entries = [primary];
        }
        const callerId = prompt('CallerID eşleşmesi (isteğe bağlı exact/pattern):', primary.callerIdMatch || '');
        if (callerId !== null) {
            if (callerId && !this.validExtensionPattern(callerId)) return Astera.toast('CallerID pattern geçersiz', true);
            primary.callerIdMatch = callerId || null;
        }
        const role = prompt('Rol: entry, standard veya subroutine', context.role);
        if (role !== null && ['entry', 'standard', 'subroutine'].includes(role)) {
            if (role === 'entry') this.document.contexts.forEach((item) => { if (item !== context && item.role === 'entry') item.role = 'standard'; });
            context.role = role;
        }
        const status = prompt('Durum: draft, ready veya disabled', context.status);
        if (status !== null && ['draft', 'ready', 'disabled'].includes(status)) context.status = status;
        this.render();
    },
    duplicateContext() {
        const source = this.context();
        if (!source) return;
        const name = prompt('Kopya context adı:', `${source.name} Kopya`);
        if (!name) return;
        const copy = JSON.parse(JSON.stringify(source));
        copy.key = this.contextKey(name);
        copy.name = name.trim();
        copy.sourceAlias = name.trim();
        copy.role = source.role === 'entry' ? 'standard' : source.role;
        copy.status = 'draft';
        const primary = (copy.entries || []).find((entry) => entry.primary);
        const pattern = prompt('Kopyanın giriş extension pattern:', primary?.pattern || 's');
        if (pattern === null || !this.validExtensionPattern(pattern)) return Astera.toast('Extension pattern geçersiz', true);
        if (primary) primary.pattern = pattern;
        const idMap = {};
        copy.nodes.forEach((node) => { const old = node.id; node.id = this.newId(node.type); idMap[old] = node.id; });
        copy.edges.forEach((edge) => {
            edge.id = this.newId('edge');
            edge.source = idMap[edge.source];
            edge.target = idMap[edge.target];
        });
        this.document.contexts.push(copy);
        this.selectedContextKey = copy.key;
        this.graph = copy;
        this.render();
    },
    deleteContext() {
        const context = this.context();
        if (!context) return;
        if (context.role === 'entry') return Astera.toast('Giriş context silinemez', true);
        if (!confirm(`${context.name} context'i silinsin mi?`)) return;
        this.document.contexts = this.document.contexts.filter((item) => item.key !== context.key);
        this.selectContext(this.document.contexts[0]?.key || '');
    },
    addNode(paletteType, x, y) {
        if (paletteType === 'start' && this.graph.nodes.some((node) => node.type === 'start')) {
            Astera.toast('Akışta yalnızca bir Başlangıç olabilir', true);
            return;
        }
        const routeType = paletteType === 'extension' || paletteType === 'queue' ? paletteType : '';
        const type = routeType ? 'route' : paletteType;
        const config = type === 'audio' ? { audioRef: '', interruptible: false }
            : type === 'dtmf' ? { promptAudioRef: '', timeoutSeconds: 5, maxAttempts: 1, options: [{ digit: '1', label: 'Seçenek 1' }] }
            : type === 'read_dtmf' ? {
                definitionRef: '', variableName: '', promptAudioRef: '', maxDigits: 2,
                attempts: 1, timeoutSeconds: 3, skipIfUnanswered: false,
                noAnswer: false, indicationTone: false
            }
            : type === 'time_condition' ? {
                startTime: '09:00', endTime: '21:00', weekdays: 'mon-sun',
                monthDays: '*', months: '*', timezone: this.inventory.pbx_timezone || ''
            }
            : type === 'route' ? { targetType: routeType, targetRef: '', ringSeconds: 30 }
            : type === 'set_variable' ? {
                targetName: '', scope: 'channel', inheritance: 'none', valueType: 'string',
                sourceType: 'literal', operands: [{ type: 'literal', value: '' }]
            }
            : type === 'http_request' ? {
                endpointRef: '', method: 'GET', path: '/', requestMode: 'query',
                timeoutMs: 5000, maxResponseBytes: 65536, responseType: 'string',
                redirectLimit: 0, parameters: [],
                output: { name: '', definitionRef: '', scope: 'channel', inheritance: 'none', valueType: 'string' }
            }
            : type === 'db_query' ? { operationRef: '', bindings: [], outputs: [] }
            : ['goto_context', 'gosub_context'].includes(type) ? { targetContextKey: '', loopGuard: 0 } : {};
        const node = { id: this.newId(type), type, label: this.typeLabel({ type, config }), x: Math.max(0, x), y: Math.max(0, y), config };
        this.graph.nodes.push(node);
        this.selectedId = node.id;
        this.render();
    },
    deleteNode(id) {
        this.graph.nodes = this.graph.nodes.filter((node) => node.id !== id);
        this.graph.edges = this.graph.edges.filter((edge) => edge.source !== id && edge.target !== id);
        if (this.selectedId === id) this.selectedId = '';
        if (this.connectFrom === id) this.connectFrom = '';
        this.render();
    },
    connect(id) {
        if (!this.connectFrom) {
            if (['hangup', 'route', 'goto_context', 'return'].includes(this.node(id)?.type)) {
                Astera.toast('Terminal düğümden bağlantı başlatılamaz', true);
                return;
            }
            this.connectFrom = id;
            this.render();
            return;
        }
        if (this.connectFrom === id) {
            this.connectFrom = '';
            this.render();
            return;
        }
        const source = this.node(this.connectFrom);
        let port = 'out';
        if (source.type === 'dtmf') {
            const digits = (source.config.options || []).map((option) => option.digit);
            port = prompt(`Çıkış tuşu (${digits.join(', ')}):`, digits[0] || '') || '';
            if (!digits.includes(port)) {
                Astera.toast('DTMF seçeneklerinden birini seçin', true);
                return;
            }
        } else if (source.type === 'http_request') {
            port = prompt('Çıkış (success veya error):', 'success') || '';
            if (!['success', 'error'].includes(port)) {
                Astera.toast('success veya error çıkışını seçin', true);
                return;
            }
        } else if (source.type === 'db_query') {
            port = prompt('Çıkış (success, not_found, error veya timeout):', 'success') || '';
            if (!['success', 'not_found', 'error', 'timeout'].includes(port)) {
                Astera.toast('success, not_found, error veya timeout çıkışını seçin', true);
                return;
            }
        } else if (source.type === 'time_condition') {
            port = prompt('Çıkış (match veya no_match):', 'match') || '';
            if (!['match', 'no_match'].includes(port)) {
                Astera.toast('match veya no_match çıkışını seçin', true);
                return;
            }
        } else if (source.type === 'read_dtmf') {
            port = prompt('Çıkış (success, timeout veya error):', 'success') || '';
            if (!['success', 'timeout', 'error'].includes(port)) {
                Astera.toast('success, timeout veya error çıkışını seçin', true);
                return;
            }
        }
        this.graph.edges = this.graph.edges.filter((edge) => !(edge.source === source.id && edge.sourcePort === port));
        this.graph.edges.push({ id: this.newId('edge'), source: source.id, target: id, sourcePort: port, targetPort: 'in' });
        this.connectFrom = '';
        this.render();
    },
    render() {
        this.renderContexts();
        const container = this.el('vivrNodes');
        if (!container) return;
        container.innerHTML = '';
        this.graph.nodes.forEach((node) => {
            const element = document.createElement('div');
            element.className = `visual-ivr-node${node.id === this.selectedId ? ' selected' : ''}${node.id === this.connectFrom ? ' connecting' : ''}`;
            element.style.left = `${node.x}px`;
            element.style.top = `${node.y}px`;
            element.dataset.id = node.id;
            element.innerHTML = `<strong>${this.esc(node.label || this.typeLabel(node))}</strong><small>${this.esc(this.typeLabel(node))}</small>
                <div class="visual-ivr-node-actions"><button type="button">Bağla</button><button type="button">Sil</button></div>`;
            element.onclick = () => { this.selectedId = node.id; this.render(); };
            element.querySelectorAll('button')[0].onclick = (event) => { event.stopPropagation(); this.connect(node.id); };
            element.querySelectorAll('button')[1].onclick = (event) => { event.stopPropagation(); this.deleteNode(node.id); };
            this.makeDraggable(element, node);
            container.appendChild(element);
        });
        this.el('vivrEmpty').hidden = this.graph.nodes.length > 0;
        this.renderEdges();
        this.renderProperties();
    },
    renderContexts() {
        const list = this.el('vivrContexts');
        const context = this.context();
        if (!list) {
            if (this.el('vivrContextTitle')) this.el('vivrContextTitle').textContent = context?.name || 'Context seçin';
            if (this.el('vivrContextMeta')) this.el('vivrContextMeta').textContent = context
                ? `${context.sourceAlias || context.key} · ${context.role} · ${context.status}` : '';
            return;
        }
        list.innerHTML = `<table class="visual-ivr-context-table"><thead><tr><th>Context Name</th><th>Entry Pattern</th><th>Description</th><th>Role</th><th>Status / Version</th><th>Düğümler</th></tr></thead><tbody>${
            this.document.contexts.map((context) =>
                `<tr tabindex="0" class="visual-ivr-context-row${context.key === this.selectedContextKey ? ' active' : ''}" data-context="${this.esc(context.key)}">
                    <td><strong>${this.esc(context.name)}</strong><small>${this.esc(context.sourceAlias || context.key)}</small></td>
                    <td><code>${this.esc((context.entries || []).find((entry) => entry.primary)?.pattern || 's')}</code></td>
                    <td>${this.esc(context.description || '—')}</td><td>${this.esc(context.role)}</td>
                    <td>${this.esc(context.status)} · v${this.versionNumber || 'yeni'}</td><td>${context.nodes.length}</td>
                    <td><div class="visual-ivr-card-actions">
                        <button class="btn sm primary" type="button" data-context-open="${this.esc(context.key)}">Designer</button>
                        <button class="btn sm" type="button" data-context-rename="${this.esc(context.key)}">Düzenle</button>
                        <button class="btn sm" type="button" data-context-copy="${this.esc(context.key)}">Kopyala</button>
                        <button class="btn sm danger" type="button" data-context-delete="${this.esc(context.key)}">Sil</button>
                    </div></td></tr>`
            ).join('')
        }</tbody></table>`;
        list.querySelector('thead tr')?.insertAdjacentHTML('beforeend', '<th>Actions</th>');
        list.querySelectorAll('[data-context]').forEach((row) => {
            row.onclick = () => {
                this.selectedContextKey = row.dataset.context;
                this.graph = this.context() || { nodes: [], edges: [] };
                this.renderContexts();
            };
            row.ondblclick = () => this.openDesigner(row.dataset.context);
            row.onkeydown = (event) => {
                if (event.key === 'Enter') this.openDesigner(row.dataset.context);
                else if (event.key === ' ') {
                    event.preventDefault();
                    row.click();
                }
            };
        });
        const selectForAction = (key) => {
            this.selectedContextKey = key;
            this.graph = this.context() || { nodes: [], edges: [] };
        };
        list.querySelectorAll('[data-context-open]').forEach((button) => button.onclick = (event) => {
            event.stopPropagation();
            this.openDesigner(button.dataset.contextOpen);
        });
        list.querySelectorAll('[data-context-rename]').forEach((button) => button.onclick = (event) => {
            event.stopPropagation(); selectForAction(button.dataset.contextRename); this.renameContext();
        });
        list.querySelectorAll('[data-context-copy]').forEach((button) => button.onclick = (event) => {
            event.stopPropagation(); selectForAction(button.dataset.contextCopy); this.duplicateContext();
        });
        list.querySelectorAll('[data-context-delete]').forEach((button) => button.onclick = (event) => {
            event.stopPropagation(); selectForAction(button.dataset.contextDelete); this.deleteContext();
        });
        const selected = this.context();
        if (this.el('vivrContextTitle')) this.el('vivrContextTitle').textContent = selected?.name || 'Context seçin';
        if (this.el('vivrContextMeta')) this.el('vivrContextMeta').textContent = selected
            ? `${selected.sourceAlias || selected.key} · ${selected.role} · ${selected.status}` : '';
    },
    makeDraggable(element, node) {
        element.onpointerdown = (event) => {
            if (event.target.tagName === 'BUTTON' || event.target.closest('input,select')) return;
            const startX = event.clientX;
            const startY = event.clientY;
            const originX = node.x;
            const originY = node.y;
            element.setPointerCapture(event.pointerId);
            element.onpointermove = (move) => {
                node.x = Math.max(0, originX + (move.clientX - startX) / this.zoom);
                node.y = Math.max(0, originY + (move.clientY - startY) / this.zoom);
                element.style.left = `${node.x}px`;
                element.style.top = `${node.y}px`;
                this.renderEdges();
            };
            element.onpointerup = () => { element.onpointermove = null; };
        };
    },
    renderEdges() {
        const svg = this.el('vivrEdges');
        svg.innerHTML = '<defs><marker id="vivrArrow" markerWidth="8" markerHeight="8" refX="7" refY="3" orient="auto"><path d="M0,0 L0,6 L8,3 z" fill="#64748b"/></marker></defs>';
        this.graph.edges.forEach((edge) => {
            const source = this.node(edge.source);
            const target = this.node(edge.target);
            if (!source || !target) return;
            const x1 = source.x + 166, y1 = source.y + 40, x2 = target.x, y2 = target.y + 40;
            const bend = Math.max(45, Math.abs(x2 - x1) / 2);
            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('class', 'visual-ivr-edge');
            path.setAttribute('d', `M${x1},${y1} C${x1 + bend},${y1} ${x2 - bend},${y2} ${x2},${y2}`);
            svg.appendChild(path);
            if (edge.sourcePort !== 'out') {
                const text = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                text.setAttribute('x', String(x1 + 8));
                text.setAttribute('y', String(y1 - 7));
                text.textContent = edge.sourcePort;
                svg.appendChild(text);
            }
        });
    },
    options(values, selected) {
        return values.map((value) => `<option value="${this.esc(value)}" ${value === selected ? 'selected' : ''}>${this.esc(value)}</option>`).join('');
    },
    variableOperandEditor(node) {
        const callFields = [
            ['callerid_num', 'CALLERID(num)'], ['callerid_name', 'CALLERID(name)'],
            ['callerid_dnid', 'CALLERID(dnid)'], ['ani', 'ANI'], ['rdnis', 'RDNIS']
        ];
        const systemFields = [
            ['exten', 'EXTEN'], ['context', 'CONTEXT'], ['uniqueid', 'UNIQUEID'],
            ['linkedid', 'LINKEDID'], ['channel', 'CHANNEL']
        ];
        const row = (operand, index, editable = false, removable = false) => {
            const type = operand.type || 'literal';
            const typeSelect = editable ? `<select data-operand-type="${index}">
                <option value="literal" ${type === 'literal' ? 'selected' : ''}>Literal</option>
                <option value="existing_variable" ${type === 'existing_variable' ? 'selected' : ''}>Mevcut Değişken</option>
                <option value="call_field" ${type === 'call_field' ? 'selected' : ''}>Çağrı Alanı</option>
                <option value="system_field" ${type === 'system_field' ? 'selected' : ''}>Sistem Alanı</option>
            </select>` : '';
            let value = '';
            if (type === 'literal') value = `<input data-operand-value="${index}" maxlength="1024" value="${this.esc(operand.value || '')}" placeholder="Sabit değer">`;
            else if (type === 'existing_variable') value = `<select data-operand-name="${index}"><option value="">Değişken seçin</option>${this.variableDefinitions().map((definition) =>
                `<option value="${this.esc(definition.name)}" ${definition.name === operand.name ? 'selected' : ''}>${this.esc(definition.name)} · ${this.esc(definition.type)}</option>`
            ).join('')}</select>`;
            else {
                const fields = type === 'call_field' ? callFields : systemFields;
                value = `<select data-operand-field="${index}">${fields.map(([key, label]) =>
                    `<option value="${key}" ${key === operand.field ? 'selected' : ''}>${label}</option>`
                ).join('')}</select>`;
            }
            return `<div class="visual-ivr-option">${typeSelect}${value}${
                removable ? `<button type="button" data-operand-delete="${index}">×</button>` : ''
            }</div>`;
        };
        const operands = node.config.operands || [];
        const concatenate = node.config.sourceType === 'concatenate';
        const expression = node.config.sourceType === 'expression';
        return operands.map((operand, index) => row(operand, index, concatenate || expression, concatenate)).join('')
            + (node.config.sourceType === 'concatenate'
                ? '<button class="btn sm" type="button" id="vivrAddOperand">Parça ekle</button>' : '');
    },
    variableSetPreview(config) {
        let target = config.targetName || 'Degisken';
        if (config.scope === 'local') target = `LOCAL(${target})`;
        else if (config.inheritance === 'single') target = `_${target}`;
        else if (config.inheritance === 'recursive') target = `__${target}`;
        const fields = {
            callerid_num: 'CALLERID(num)', callerid_name: 'CALLERID(name)',
            callerid_dnid: 'CALLERID(dnid)', ani: 'ANI', rdnis: 'RDNIS',
            exten: 'EXTEN', context: 'CONTEXT', uniqueid: 'UNIQUEID',
            linkedid: 'LINKEDID', channel: 'CHANNEL'
        };
        const value = (config.operands || []).map((operand) => {
            if (operand.type === 'literal') return String(operand.value || '').replace(/[\\,();]/g, '\\$&');
            if (operand.type === 'existing_variable') return '${' + (operand.name || 'Degisken') + '}';
            return '${' + (fields[operand.field] || 'ALAN') + '}';
        });
        if (config.sourceType === 'expression') {
            const left = value[0] || '', right = value[1] || '';
            const expression = {
                tolower: `\${TOLOWER(${left})}`, toupper: `\${TOUPPER(${left})}`,
                len: `\${LEN(${left})}`, eq: `$["${left}"="${right}"]`,
                ne: `$["${left}"!="${right}"]`, add: `$[${left} + ${right}]`,
                sub: `$[${left} - ${right}]`, mul: `$[${left} * ${right}]`,
                div: `$[${left} / ${right}]`
            }[config.functionName] || '';
            return `same => n,Set(${target}=${expression})`;
        }
        return `same => n,Set(${target}=${value.join('')})`;
    },
    renderProperties() {
        const form = this.el('vivrProperties');
        const node = this.node(this.selectedId);
        if (!node) {
            form.innerHTML = '<p class="muted">Düzenlemek için bir düğüm seçin.</p>';
            return;
        }
        let html = `<label>Etiket<input name="label" maxlength="160" value="${this.esc(node.label)}"></label>`;
        if (node.type === 'audio') {
            html += `<label>Ses kaydı<select name="audioRef"><option value="">Seçin</option>${this.options(this.inventory.audio || [], node.config.audioRef)}</select></label>
                <label><input type="checkbox" name="interruptible" ${node.config.interruptible ? 'checked' : ''}> Tuşlama ile kesilebilir</label>`;
        } else if (node.type === 'dtmf') {
            html += `<label>Menü sesi<select name="promptAudioRef"><option value="">Sessizlik</option>${this.options(this.inventory.audio || [], node.config.promptAudioRef)}</select></label>
                <label>Zaman aşımı<input type="number" name="timeoutSeconds" min="1" max="60" value="${node.config.timeoutSeconds}"></label>
                <label>Deneme<input type="number" name="maxAttempts" min="1" max="5" value="${node.config.maxAttempts}"></label>
                <div id="vivrOptions">${(node.config.options || []).map((option, index) => `<div class="visual-ivr-option"><input data-digit="${index}" maxlength="4" value="${this.esc(option.digit)}"><input data-option-label="${index}" value="${this.esc(option.label)}"><button type="button" data-option-delete="${index}">×</button></div>`).join('')}</div>
                <button class="btn sm" type="button" id="vivrAddOption">Seçenek ekle</button>`;
        } else if (node.type === 'time_condition') {
            html += `<label>Başlangıç<input type="time" name="startTime" value="${this.esc(node.config.startTime || '09:00')}"></label>
                <label>Bitiş<input type="time" name="endTime" value="${this.esc(node.config.endTime || '21:00')}"></label>
                <label>Haftanın günleri<input name="weekdays" value="${this.esc(node.config.weekdays || '*')}" placeholder="mon-fri veya mon,wed,fri"></label>
                <label>Ayın günleri<input name="monthDays" value="${this.esc(node.config.monthDays || '*')}" placeholder="* veya 1-15,20"></label>
                <label>Aylar<input name="months" value="${this.esc(node.config.months || '*')}" placeholder="* veya jan-mar,dec"></label>
                <label>Saat dilimi<input name="timezone" value="${this.esc(node.config.timezone || '')}" placeholder="Europe/Istanbul"></label>
                <p class="muted visual-ivr-wide">Günler: Pzt=mon, Sal=tue, Çar=wed, Per=thu, Cum=fri, Cmt=sat, Paz=sun. Başlangıç bitişten büyükse geceye taşan aralık olarak derlenir.</p>`;
        } else if (node.type === 'read_dtmf') {
            const definitions = this.variableDefinitions();
            html += `<label>Hedef değişken<select name="readDefinitionRef"><option value="">Değişken seçin</option>${definitions.map((definition) =>
                    `<option value="${this.esc(definition.key)}" ${definition.key === node.config.definitionRef ? 'selected' : ''}>${this.esc(definition.name)} · ${this.esc(definition.type)}</option>`
                ).join('')}</select></label>
                <label>Prompt kaydı<select name="promptAudioRef"><option value="">Sessiz</option>${this.options(this.inventory.audio || [], node.config.promptAudioRef)}</select></label>
                <label>En çok hane<input type="number" name="maxDigits" min="1" max="255" value="${Number(node.config.maxDigits || 1)}"></label>
                <label>Deneme sayısı<input type="number" name="attempts" min="1" max="10" value="${Number(node.config.attempts || 1)}"></label>
                <label>Zaman aşımı (sn)<input type="number" name="timeoutSeconds" min="1" max="60" value="${Number(node.config.timeoutSeconds || 3)}"></label>
                <label><input type="checkbox" name="skipIfUnanswered" ${node.config.skipIfUnanswered ? 'checked' : ''}> Çağrı cevaplanmadıysa atla (s)</label>
                <label><input type="checkbox" name="noAnswer" ${node.config.noAnswer ? 'checked' : ''}> Çağrıyı cevaplama (n)</label>
                <label><input type="checkbox" name="indicationTone" ${node.config.indicationTone ? 'checked' : ''}> Promptu indication tone olarak çal (i)</label>
                <p class="muted visual-ivr-wide">Çıkışlar READSTATUS ile success (OK), timeout (TIMEOUT) ve error olarak ayrılır.</p>`;
        } else if (node.type === 'route') {
            const routeTypes = { extension: 'Dahili', queue: 'Kuyruk', ringgroup: 'Ring grup', ivr: 'IVR', time: 'Zaman koşulu', announcement: 'Duyuru', conference: 'Konferans', flow: 'Gündüz / gece', disa: 'DISA', paging: 'Anons / page', custom: 'Özel hedef', hangup: 'Kapat' };
            let targets = (this.inventory.route_destinations?.[node.config.targetType] || []).map((item) => ({ id: String(item.id), label: item.label || item.id }));
            if (!targets.length && ['extension', 'queue'].includes(node.config.targetType)) {
                targets = (node.config.targetType === 'queue' ? this.inventory.queues : this.inventory.extensions).map((value) => ({ id: String(value), label: String(value) }));
            }
            const legacy = node.config.targetRef && !targets.some((item) => item.id === node.config.targetRef);
            html += `<label>Hedef türü<select name="targetType">${Object.entries(routeTypes).map(([value, label]) => `<option value="${value}" ${node.config.targetType === value ? 'selected' : ''}>${this.esc(label)}</option>`).join('')}</select></label>
                <label>Hedef<select name="targetRef"><option value="">Seçin</option>${legacy ? `<option value="${this.esc(node.config.targetRef)}" selected>${this.esc(node.config.targetRef)} · eski serbest hedef (salt okunur)</option>` : ''}${targets.map((item) => `<option value="${this.esc(item.id)}" ${item.id === node.config.targetRef ? 'selected' : ''}>${this.esc(item.label)}</option>`).join('')}</select></label>
                <label>Çalma süresi<input type="number" name="ringSeconds" min="5" max="300" value="${node.config.ringSeconds}"></label>`;
        } else if (node.type === 'set_variable') {
            const definitions = this.variableDefinitions();
            html += `<label>Değişken tanımı<select name="definitionRef"><option value="">Eski / serbest değişken</option>${definitions.map((definition) => `<option value="${this.esc(definition.key)}" ${definition.key === node.config.definitionRef ? 'selected' : ''}>${this.esc(definition.name)} · ${this.esc(definition.type)}</option>`).join('')}</select></label>
                <label>Hedef değişken<input name="targetName" maxlength="64" pattern="[A-Za-z][A-Za-z0-9_]{0,63}" value="${this.esc(node.config.targetName || '')}"></label>
                <label>Kapsam<select name="scope"><option value="channel" ${node.config.scope === 'channel' ? 'selected' : ''}>Channel</option><option value="local" ${node.config.scope === 'local' ? 'selected' : ''}>Local (Gosub)</option></select></label>
                <label>Kalıtım<select name="inheritance" ${node.config.scope === 'local' ? 'disabled' : ''}><option value="none" ${node.config.inheritance === 'none' ? 'selected' : ''}>Yok</option><option value="single" ${node.config.inheritance === 'single' ? 'selected' : ''}>Tek seviye (_VAR)</option><option value="recursive" ${node.config.inheritance === 'recursive' ? 'selected' : ''}>Sürekli (__VAR)</option></select></label>
                <label>Tip<select name="valueType"><option value="string" ${node.config.valueType === 'string' ? 'selected' : ''}>String</option><option value="number" ${node.config.valueType === 'number' ? 'selected' : ''}>Number</option><option value="boolean" ${node.config.valueType === 'boolean' ? 'selected' : ''}>Boolean</option></select></label>
                <label>Değer kaynağı<select name="sourceType"><optgroup label="Channel Variables"><option value="existing_variable" ${node.config.sourceType === 'existing_variable' ? 'selected' : ''}>Tanımlı proje değişkeni</option></optgroup><optgroup label="Call"><option value="call_field" ${node.config.sourceType === 'call_field' ? 'selected' : ''}>CallerID / ANI alanı</option></optgroup><optgroup label="Data"><option value="literal" ${node.config.sourceType === 'literal' ? 'selected' : ''}>Literal</option><option value="concatenate" ${node.config.sourceType === 'concatenate' ? 'selected' : ''}>Birleştir</option></optgroup><optgroup label="Other / System"><option value="system_field" ${node.config.sourceType === 'system_field' ? 'selected' : ''}>Sistem Alanı</option></optgroup><optgroup label="Global Variables (admin-safe)"><option disabled>Devre dışı — tenantlar arası risk</option></optgroup><optgroup label="Speech"><option disabled>ASR yapılandırılmadı</option></optgroup><optgroup label="All Functions (allowlist)"><option value="expression" ${node.config.sourceType === 'expression' ? 'selected' : ''}>Güvenli ifade oluşturucu</option></optgroup></select></label>
                ${node.config.sourceType === 'expression' ? `<label>İşlev<select name="functionName"><optgroup label="Data / String"><option value="tolower" ${node.config.functionName === 'tolower' ? 'selected' : ''}>TOLOWER</option><option value="toupper" ${node.config.functionName === 'toupper' ? 'selected' : ''}>TOUPPER</option><option value="len" ${node.config.functionName === 'len' ? 'selected' : ''}>LEN</option></optgroup><optgroup label="Logical"><option value="eq" ${node.config.functionName === 'eq' ? 'selected' : ''}>Eşit</option><option value="ne" ${node.config.functionName === 'ne' ? 'selected' : ''}>Eşit değil</option></optgroup><optgroup label="Math"><option value="add" ${node.config.functionName === 'add' ? 'selected' : ''}>Topla</option><option value="sub" ${node.config.functionName === 'sub' ? 'selected' : ''}>Çıkar</option><option value="mul" ${node.config.functionName === 'mul' ? 'selected' : ''}>Çarp</option><option value="div" ${node.config.functionName === 'div' ? 'selected' : ''}>Böl</option></optgroup></select></label>` : ''}
                <div class="visual-ivr-wide">${this.variableOperandEditor(node)}</div>
                <p class="muted visual-ivr-wide"><strong>Üretilen satır:</strong><br><code>${this.esc(this.variableSetPreview(node.config))}</code></p>`;
        } else if (node.type === 'http_request') {
            const endpoints = this.inventory.http_endpoints || [];
            const definitions = this.variableDefinitions();
            const endpoint = endpoints.find((item) => item.key === node.config.endpointRef);
            const fullUrl = endpoint ? `${endpoint.scheme}://${endpoint.host}:${endpoint.port}${endpoint.basePath || ''}${node.config.path || ''}` : 'Allowlist endpoint seçin';
            html += `<label>Endpoint<select name="endpointRef"><option value="">Seçin</option>${endpoints.map((item) =>
                    `<option value="${this.esc(item.key)}" ${item.key === node.config.endpointRef ? 'selected' : ''}>${this.esc(item.name)} · ${this.esc(item.scheme)}://${this.esc(item.host)}:${Number(item.port)}</option>`
                ).join('')}</select></label>
                <label>Metot<select name="method"><option value="GET" ${node.config.method === 'GET' ? 'selected' : ''}>GET</option><option value="POST" ${node.config.method === 'POST' ? 'selected' : ''}>POST</option></select></label>
                <label>Statik yol<input name="path" maxlength="512" value="${this.esc(node.config.path || '/')}"></label>
                <label>Parametre modu<select name="requestMode"><option value="query" ${node.config.requestMode === 'query' ? 'selected' : ''}>Query</option><option value="json" ${node.config.requestMode === 'json' ? 'selected' : ''}>JSON body</option></select></label>
                <label>Zaman aşımı (ms)<input type="number" name="timeoutMs" min="100" max="30000" value="${Number(node.config.timeoutMs || 5000)}"></label>
                <label>En çok yanıt (byte)<input type="number" name="maxResponseBytes" min="1" max="1048576" value="${Number(node.config.maxResponseBytes || 65536)}"></label>
                <label>Yanıt tipi<select name="responseType"><option value="string" ${node.config.responseType === 'string' ? 'selected' : ''}>String</option><option value="number" ${node.config.responseType === 'number' ? 'selected' : ''}>Number</option><option value="boolean" ${node.config.responseType === 'boolean' ? 'selected' : ''}>Boolean</option><option value="json" ${node.config.responseType === 'json' ? 'selected' : ''}>JSON</option></select></label>
                <label>Çıktı değişken tanımı<select name="outputDefinitionRef"><option value="">Eski / serbest değişken</option>${definitions.filter((definition) => definition.type === node.config.responseType).map((definition) => `<option value="${this.esc(definition.key)}" ${definition.key === node.config.output?.definitionRef ? 'selected' : ''}>${this.esc(definition.name)} · ${this.esc(definition.type)}</option>`).join('')}</select></label>
                <label>Çıktı değişkeni<input name="outputName" maxlength="64" value="${this.esc(node.config.output?.name || '')}"></label>
                <label>Çıktı kapsamı<select name="outputScope"><option value="channel" ${node.config.output?.scope === 'channel' ? 'selected' : ''}>Channel</option><option value="local" ${node.config.output?.scope === 'local' ? 'selected' : ''}>Local</option></select></label>
                <label>Çıktı kalıtımı<select name="outputInheritance"><option value="none" ${node.config.output?.inheritance === 'none' ? 'selected' : ''}>Yok</option><option value="single" ${node.config.output?.inheritance === 'single' ? 'selected' : ''}>_VAR</option><option value="recursive" ${node.config.output?.inheritance === 'recursive' ? 'selected' : ''}>__VAR</option></select></label>
                <div class="visual-ivr-wide"><strong>Parametreler</strong><div id="vivrHttpParameters">${(node.config.parameters || []).map((parameter, index) => {
                    const source = parameter.sourceType || 'variable';
                    const valueEditor = source === 'secret_ref'
                        ? `<select data-http-value="${index}"><option value="">Secret seçin</option>${(this.inventory.http_secret_refs || []).map((secret) => `<option value="${this.esc(secret.key)}" ${secret.key === parameter.value ? 'selected' : ''}>${this.esc(secret.name)}</option>`).join('')}</select>`
                        : source === 'variable'
                            ? `<select data-http-value="${index}"><option value="">Değişken seçin</option>${definitions.map((definition) => `<option value="${this.esc(definition.name)}" ${definition.name === parameter.value ? 'selected' : ''}>${this.esc(definition.name)} · ${this.esc(definition.type)}</option>`).join('')}</select>`
                            : `<input data-http-value="${index}" maxlength="1024" value="${this.esc(parameter.value || '')}" placeholder="Sabit değer">`;
                    return `<div class="visual-ivr-option"><input data-http-name="${index}" maxlength="64" value="${this.esc(parameter.name || '')}" placeholder="Parametre adı"><select data-http-source="${index}"><option value="variable" ${source === 'variable' ? 'selected' : ''}>Değişken</option><option value="literal" ${source === 'literal' ? 'selected' : ''}>Literal</option>${(this.inventory.http_secret_refs || []).length ? `<option value="secret_ref" ${source === 'secret_ref' ? 'selected' : ''}>Secret reference</option>` : ''}</select>${valueEditor}<button type="button" data-http-delete="${index}">×</button></div>`;
                }).join('')}</div><button class="btn sm" type="button" id="vivrAddHttpParameter">Parametre ekle</button></div>
                <p class="muted visual-ivr-wide"><strong>URL:</strong> ${this.esc(fullUrl)}<br>Parolalar dialplan'a yazılmaz. Önizleme, sunucudaki AGI runtime kurulumunu doğrular; runtime yoksa düğüm güvenli biçimde error çıkışına gider.</p>`;
        } else if (node.type === 'db_query') {
            const operations = this.inventory.db_operations || [];
            const operation = operations.find((item) => item.key === node.config.operationRef);
            const definitions = this.variableDefinitions();
            html += `<label>Kayıtlı operasyon<select name="dbOperationRef"><option value="">Seçin</option>${operations.map((item) =>
                    `<option value="${this.esc(item.key)}" ${item.key === node.config.operationRef ? 'selected' : ''}>${this.esc(item.name)} · ${this.esc(item.connectionName)} · r${Number(item.revision)}</option>`
                ).join('')}</select></label>
                <div class="visual-ivr-wide"><strong>Parametre bindingleri</strong>${(node.config.bindings || []).map((binding, index) => {
                    const definition = (operation?.parameters || []).find((item) => item.name === binding.name);
                    const source = binding.sourceType || 'variable';
                    const editor = source === 'variable'
                        ? `<select data-db-binding-value="${index}"><option value="">Değişken seçin</option>${definitions.map((item) => `<option value="${this.esc(item.name)}" ${item.name === binding.value ? 'selected' : ''}>${this.esc(item.name)} · ${this.esc(item.type)}</option>`).join('')}</select>`
                        : `<input data-db-binding-value="${index}" maxlength="4096" value="${this.esc(binding.value || '')}" placeholder="${source === 'secret_ref' ? 'env:ASTERA_IVR_DB_...' : 'Literal'}">`;
                    return `<div class="visual-ivr-option"><code>${this.esc(binding.name)}</code><small>${this.esc(definition?.type || '')}</small><select data-db-binding-source="${index}"><option value="variable" ${source === 'variable' ? 'selected' : ''}>Değişken</option><option value="literal" ${source === 'literal' ? 'selected' : ''}>Literal</option><option value="secret_ref" ${source === 'secret_ref' ? 'selected' : ''}>Secret ref</option></select>${editor}</div>`;
                }).join('')}</div>
                <div class="visual-ivr-wide"><strong>Sonuç eşlemeleri</strong>${(node.config.outputs || []).map((output, index) => {
                    const expected = (operation?.outputs || []).find((item) => item.field === output.field);
                    const variableType = expected?.type === 'integer' ? 'number' : (expected?.type || 'string');
                    return `<div class="visual-ivr-option"><code>${this.esc(output.field)}</code><select data-db-output-definition="${index}"><option value="">Değişken seçin</option>${definitions.filter((item) => item.type === variableType).map((item) => `<option value="${this.esc(item.key)}" ${item.key === output.definitionRef ? 'selected' : ''}>${this.esc(item.name)} · ${this.esc(item.type)}</option>`).join('')}</select></div>`;
                }).join('')}</div>
                <p class="muted visual-ivr-wide">Host, kullanıcı, parola ve SQL grafikte tutulmaz. Yalnız yönetici tarafından kaydedilmiş salt-okunur operasyon referansı kullanılır.</p>`;
        } else if (['goto_context', 'gosub_context'].includes(node.type)) {
            const candidates = this.document.contexts.filter((context) =>
                context.key !== this.selectedContextKey
                && (node.type !== 'gosub_context' || context.role === 'subroutine')
            );
            html += `<label>Hedef context<select name="targetContextKey"><option value="">Seçin</option>${
                candidates.map((context) => `<option value="${this.esc(context.key)}" ${context.key === node.config.targetContextKey ? 'selected' : ''}>${this.esc(context.name)} · ${this.esc(context.role)}</option>`).join('')
            }</select></label>
                <label>Döngü/Gosub koruması<input type="number" name="loopGuard" min="0" max="100" value="${Number(node.config.loopGuard || 0)}"></label>`;
        }
        const outgoing = this.graph.edges.filter((edge) => edge.source === node.id);
        if (outgoing.length) html += `<h3>Bağlantılar</h3>${outgoing.map((edge) => `<button class="btn sm danger" type="button" data-edge-delete="${edge.id}">${this.esc(edge.sourcePort)} → ${this.esc(this.node(edge.target)?.label || edge.target)} · Sil</button>`).join('')}`;
        form.innerHTML = html;
        form.oninput = (event) => this.updateProperty(node, event.target);
        form.onchange = (event) => this.updateProperty(node, event.target, true);
        form.querySelector('#vivrAddOption')?.addEventListener('click', () => {
            node.config.options.push({ digit: '', label: '' });
            this.render();
        });
        form.querySelectorAll('[data-option-delete]').forEach((button) => button.onclick = () => {
            const removed = node.config.options.splice(Number(button.dataset.optionDelete), 1)[0];
            this.graph.edges = this.graph.edges.filter((edge) => !(edge.source === node.id && edge.sourcePort === removed?.digit));
            this.render();
        });
        form.querySelectorAll('[data-edge-delete]').forEach((button) => button.onclick = () => {
            this.graph.edges = this.graph.edges.filter((edge) => edge.id !== button.dataset.edgeDelete);
            this.render();
        });
        form.querySelectorAll('[data-operand-type]').forEach((field) => field.onchange = () => {
            const index = Number(field.dataset.operandType);
            node.config.operands[index] = field.value === 'literal' ? { type: 'literal', value: '' }
                : field.value === 'existing_variable' ? { type: 'existing_variable', name: '' }
                : { type: field.value, field: field.value === 'call_field' ? 'callerid_num' : 'exten' };
            this.render();
        });
        form.querySelectorAll('[data-operand-value]').forEach((field) => field.oninput = () => {
            node.config.operands[Number(field.dataset.operandValue)].value = field.value;
        });
        form.querySelectorAll('[data-operand-name]').forEach((field) => field.oninput = () => {
            node.config.operands[Number(field.dataset.operandName)].name = field.value;
        });
        form.querySelectorAll('[data-operand-field]').forEach((field) => field.onchange = () => {
            node.config.operands[Number(field.dataset.operandField)].field = field.value;
            this.render();
        });
        form.querySelectorAll('[data-operand-delete]').forEach((button) => button.onclick = () => {
            node.config.operands.splice(Number(button.dataset.operandDelete), 1);
            this.render();
        });
        form.querySelector('#vivrAddOperand')?.addEventListener('click', () => {
            node.config.operands.push({ type: 'literal', value: '' });
            this.render();
        });
        form.querySelectorAll('[data-http-name]').forEach((field) => field.oninput = () => {
            node.config.parameters[Number(field.dataset.httpName)].name = field.value;
        });
        form.querySelectorAll('[data-http-source]').forEach((field) => field.onchange = () => {
            const parameter = node.config.parameters[Number(field.dataset.httpSource)];
            parameter.sourceType = field.value;
            parameter.value = '';
            this.render();
        });
        form.querySelectorAll('[data-http-value]').forEach((field) => field.oninput = () => {
            node.config.parameters[Number(field.dataset.httpValue)].value = field.value;
        });
        form.querySelectorAll('[data-http-delete]').forEach((button) => button.onclick = () => {
            node.config.parameters.splice(Number(button.dataset.httpDelete), 1);
            this.render();
        });
        form.querySelector('#vivrAddHttpParameter')?.addEventListener('click', () => {
            node.config.parameters.push({ name: '', sourceType: 'variable', value: '' });
            this.render();
        });
        form.querySelectorAll('[data-db-binding-source]').forEach((field) => field.onchange = () => {
            const binding = node.config.bindings[Number(field.dataset.dbBindingSource)];
            binding.sourceType = field.value;
            binding.value = '';
            this.render();
        });
        form.querySelectorAll('[data-db-binding-value]').forEach((field) => field.oninput = () => {
            node.config.bindings[Number(field.dataset.dbBindingValue)].value = field.value;
        });
        form.querySelectorAll('[data-db-output-definition]').forEach((field) => field.onchange = () => {
            const output = node.config.outputs[Number(field.dataset.dbOutputDefinition)];
            const definition = this.variableDefinitions().find((item) => item.key === field.value);
            output.definitionRef = field.value;
            output.name = definition?.name || '';
            output.scope = definition?.scope || 'channel';
            output.inheritance = definition?.inheritance || 'none';
            output.valueType = definition?.type || 'string';
            this.render();
        });
    },
    updateProperty(node, input, rerender = false) {
        if (input.name === 'label') node.label = input.value;
        else if (input.name === 'definitionRef') {
            node.config.definitionRef = input.value;
            const definition = this.variableDefinitions().find((item) => item.key === input.value);
            if (definition) {
                node.config.targetName = definition.name;
                node.config.valueType = definition.type;
                node.config.scope = definition.scope;
                node.config.inheritance = definition.inheritance;
            }
            rerender = true;
        }
        else if (['audioRef', 'promptAudioRef', 'targetRef', 'targetContextKey', 'targetName',
            'valueType', 'endpointRef', 'method', 'path', 'requestMode',
            'startTime', 'endTime', 'weekdays', 'monthDays', 'months', 'timezone'].includes(input.name)) {
            node.config[input.name] = input.value;
            rerender = ['endpointRef', 'method', 'requestMode'].includes(input.name);
        }
        else if (input.name === 'scope') {
            node.config.scope = input.value;
            if (input.value === 'local') node.config.inheritance = 'none';
            rerender = true;
        }
        else if (input.name === 'inheritance') node.config.inheritance = input.value;
        else if (input.name === 'sourceType') {
            node.config.sourceType = input.value;
            node.config.functionName = input.value === 'expression' ? 'tolower' : '';
            node.config.operands = input.value === 'concatenate'
                ? [{ type: 'literal', value: '' }, { type: 'literal', value: '' }]
                : input.value === 'expression' ? [{ type: 'existing_variable', name: '' }]
                : [input.value === 'literal' ? { type: 'literal', value: '' }
                    : input.value === 'existing_variable' ? { type: 'existing_variable', name: '' }
                    : { type: input.value, field: input.value === 'call_field' ? 'callerid_num' : 'exten' }];
            rerender = true;
        }
        else if (input.name === 'functionName') {
            node.config.functionName = input.value;
            const twoArguments = ['eq', 'ne', 'add', 'sub', 'mul', 'div'].includes(input.value);
            node.config.valueType = ['eq', 'ne'].includes(input.value) ? 'boolean'
                : ['add', 'sub', 'mul', 'div', 'len'].includes(input.value) ? 'number' : 'string';
            node.config.operands = Array.from(
                { length: twoArguments ? 2 : 1 },
                (_, index) => node.config.operands[index] || { type: 'existing_variable', name: '' }
            );
            rerender = true;
        }
        else if (input.name === 'readDefinitionRef') {
            node.config.definitionRef = input.value;
            const definition = this.variableDefinitions().find((item) => item.key === input.value);
            node.config.variableName = definition?.name || '';
            rerender = true;
        }
        else if (input.name === 'dbOperationRef') {
            node.config.operationRef = input.value;
            const operation = (this.inventory.db_operations || []).find((item) => item.key === input.value);
            node.config.bindings = (operation?.parameters || []).map((item) => ({
                name: item.name, sourceType: 'variable', value: ''
            }));
            node.config.outputs = (operation?.outputs || []).map((item) => ({
                field: item.field, definitionRef: '', name: '', scope: 'channel',
                inheritance: 'none', valueType: item.type === 'integer' ? 'number' : item.type
            }));
            rerender = true;
        }
        else if (input.name === 'outputName') node.config.output.name = input.value;
        else if (input.name === 'outputDefinitionRef') {
            node.config.output.definitionRef = input.value;
            const definition = this.variableDefinitions().find((item) => item.key === input.value);
            if (definition) {
                node.config.output.name = definition.name;
                node.config.output.scope = definition.scope;
                node.config.output.inheritance = definition.inheritance;
                node.config.output.valueType = definition.type;
            }
            rerender = true;
        }
        else if (input.name === 'outputScope') {
            node.config.output.scope = input.value;
            if (input.value === 'local') node.config.output.inheritance = 'none';
            rerender = true;
        }
        else if (input.name === 'outputInheritance') node.config.output.inheritance = input.value;
        else if (input.name === 'responseType') {
            node.config.responseType = input.value;
            node.config.output.valueType = input.value;
        }
        else if (['interruptible', 'skipIfUnanswered', 'noAnswer', 'indicationTone'].includes(input.name)) {
            node.config[input.name] = input.checked;
        }
        else if (['timeoutSeconds', 'maxAttempts', 'ringSeconds', 'loopGuard',
            'timeoutMs', 'maxResponseBytes', 'maxDigits', 'attempts'].includes(input.name)) node.config[input.name] = Number(input.value);
        else if (input.name === 'targetType') {
            node.config.targetType = input.value;
            node.config.targetRef = '';
            rerender = true;
        } else if (input.dataset.digit !== undefined) {
            const option = node.config.options[Number(input.dataset.digit)];
            const old = option.digit;
            option.digit = input.value;
            this.graph.edges.forEach((edge) => { if (edge.source === node.id && edge.sourcePort === old) edge.sourcePort = input.value; });
        } else if (input.dataset.optionLabel !== undefined) {
            node.config.options[Number(input.dataset.optionLabel)].label = input.value;
        }
        if (rerender || input.name === 'label') this.render();
    },
    setZoom(value) {
        this.zoom = Math.max(.5, Math.min(1.5, Number(value.toFixed(1))));
        this.el('vivrCanvas').style.transform = `scale(${this.zoom})`;
        this.el('vivrZoomReset').textContent = `${Math.round(this.zoom * 100)}%`;
    },
    payload() { return JSON.stringify(this.document); },
    showResult(title, body) {
        this.el('vivrResultTitle').textContent = title;
        this.el('vivrResultBody').textContent = body;
        this.el('vivrResult').hidden = false;
    },
    async validate() {
        if (!this.projectId) return Astera.toast('Önce proje seçin', true);
        try {
            const response = await Astera.post('visual_ivr_validate', { document: this.payload() });
            const result = response.validation;
            this.showResult('Doğrulama', result.ok ? 'Akış geçerli.' : result.errors.join('\n'));
            Astera.toast(result.ok ? 'Akış geçerli' : 'Akışta hatalar var', !result.ok);
        } catch (error) { Astera.toast(error.message, true); }
    },
    async save() {
        if (!this.projectId) return Astera.toast('Önce proje seçin', true);
        const variableErrors = this.variableDefinitions().flatMap((item, index) =>
            this.validateVariableDraft(item, index).map((error) => `${index + 1}. satır: ${error}`));
        if (variableErrors.length) {
            this.switchModule('variables');
            this.renderVariables();
            return Astera.toast('Değişken tablosundaki hücre hatalarını düzeltin', true);
        }
        const title = prompt('Sürüm açıklaması:', `Sürüm ${this.versionNumber + 1}`);
        if (title === null) return;
        try {
            const response = await Astera.post('visual_ivr_save', { project_id: this.projectId, document: this.payload(), title });
            Astera.toast(response.message);
            this.variableDirtyCells.clear();
            sessionStorage.removeItem(`astera-vivr-draft-${this.projectId}`);
            await this.refreshProjects(this.projectId);
        } catch (error) { Astera.toast(error.message, true); }
    },
    async preview() {
        if (!this.projectId) return Astera.toast('Önce proje seçin', true);
        try {
            const response = await Astera.post('visual_ivr_preview', {
                project_id: this.projectId,
                document: this.payload(),
                target: this.el('vivrTarget').value,
                asterisk_version: this.el('vivrTarget').value === 'asterisk13' ? 13 : 22,
                version_number: this.versionNumber + 1
            });
            const notice = response.preview.deploy_ready === false
                ? `YAYINA HAZIR DEĞİL\n${(response.preview.warnings || []).join('\n')}\n\n`
                : 'Yayına hazırlık: bu önizlemede preview-only düğüm yok.\n\n';
            this.showResult(`${response.preview.target} önizleme`, notice + response.preview.dialplan);
        } catch (error) { Astera.toast(error.message, true); }
    },
    async publish() {
        if (!this.projectId || !this.versionId) {
            return Astera.toast('Önce değişmez bir sürüm kaydedin veya seçin', true);
        }
        const targetServer = prompt('Artifact hedef sunucu etiketi:', 'local');
        if (targetServer === null) return;
        if (!/^[A-Za-z0-9_.-]{1,128}$/.test(targetServer)) {
            return Astera.toast('Hedef sunucu etiketi geçersiz', true);
        }
        const target = this.el('vivrTarget').value;
        if (!confirm(`v${this.versionNumber}, ${target} için test artifact üretilecek.\nAsterisk reload yapılmayacak. Devam edilsin mi?`)) return;
        try {
            const response = await Astera.post('visual_ivr_publish', {
                project_id: this.projectId,
                version_id: this.versionId,
                asterisk_version: target === 'asterisk13' ? 13 : 22,
                target_server: targetServer
            });
            const item = response.publish;
            this.showResult(
                `${target} test artifact`,
                `${response.message}\n\nArtifact: ${item.artifact_path}\nSHA-256: ${item.checksum}\n`
                + `Giriş context: ${item.entry_context}\n\nManuel include:\n${item.manual_include}\n\n`
                + item.dialplan
            );
            Astera.toast('Test artifact üretildi; reload yapılmadı');
        } catch (error) { Astera.toast(error.message, true); }
    }
};
(() => {
    'use strict';

    const app = document.getElementById('visualIvrApp');
    if (!app) return;

    const projectSelect = document.getElementById('visualIvrProject');
    const canvas = document.getElementById('visualIvrCanvas');
    const nodesLayer = document.getElementById('visualIvrNodes');
    const edgesLayer = document.getElementById('visualIvrEdges');
    const inspector = document.getElementById('visualIvrInspector');
    const status = document.getElementById('visualIvrStatus');
    const outputCard = document.getElementById('visualIvrOutputCard');
    const output = document.getElementById('visualIvrOutput');
    const outputTitle = document.getElementById('visualIvrOutputTitle');
    const labels = {
        start: 'Başlangıç',
        audio: 'Ses çal',
        dtmf: 'DTMF menü',
        route: 'Dahili / kuyruk',
        hangup: 'Kapat'
    };
    let projects = [];
    let inventory = { extensions: [], queues: [], audio: [] };
    let graph = { nodes: [], edges: [] };
    let selectedId = '';
    let connectFrom = null;
    let latestVersion = 0;
    let counter = 1;

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[char]);

    const currentProject = () => projects.find((item) =>
        String(item.project_id) === String(projectSelect.value)
    );

    function setStatus(message, bad = false) {
        status.textContent = message;
        status.style.color = bad ? 'var(--danger,#b91c1c)' : '';
    }

    function blankGraph() {
        graph = {
            nodes: [
                { id: 'start-1', type: 'start', label: 'Başlangıç', x: 70, y: 100, config: {} },
                { id: 'hangup-1', type: 'hangup', label: 'Kapat', x: 330, y: 100, config: {} }
            ],
            edges: [
                { id: 'edge-1', source: 'start-1', target: 'hangup-1', sourcePort: 'out', targetPort: 'in' }
            ]
        };
        selectedId = 'start-1';
        counter = 2;
        latestVersion = 0;
        render();
    }

    function showOutput(title, text) {
        outputTitle.textContent = title;
        output.textContent = text;
        outputCard.hidden = false;
        outputCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function nodeSummary(node) {
        if (node.type === 'audio') return node.config.audioRef || 'Ses seçilmedi';
        if (node.type === 'dtmf') return `${(node.config.options || []).length} seçenek`;
        if (node.type === 'route') return node.config.targetRef || 'Hedef seçilmedi';
        return node.label || labels[node.type];
    }

    function render() {
        nodesLayer.innerHTML = '';
        graph.nodes.forEach((node) => {
            const element = document.createElement('button');
            element.type = 'button';
            element.className = `visual-ivr-node${selectedId === node.id ? ' selected' : ''}`
                + (connectFrom && connectFrom.node !== node.id ? ' connect-target' : '');
            element.dataset.nodeId = node.id;
            element.dataset.type = node.type;
            element.style.left = `${node.x}px`;
            element.style.top = `${node.y}px`;
            element.innerHTML = `<strong>${escapeHtml(node.label || labels[node.type])}</strong>`
                + `<small>${escapeHtml(nodeSummary(node))}</small>`;
            element.addEventListener('click', (event) => {
                event.stopPropagation();
                if (connectFrom && connectFrom.node !== node.id) {
                    connectTo(node.id);
                    return;
                }
                selectedId = node.id;
                render();
            });
            bindDrag(element, node);
            nodesLayer.appendChild(element);
        });
        renderEdges();
        renderInspector();
    }

    function bindDrag(element, node) {
        element.addEventListener('pointerdown', (event) => {
            if (event.button !== 0 || connectFrom) return;
            const origin = { x: event.clientX, y: event.clientY, left: node.x, top: node.y };
            let moved = false;
            element.setPointerCapture(event.pointerId);
            const move = (moveEvent) => {
                const dx = moveEvent.clientX - origin.x;
                const dy = moveEvent.clientY - origin.y;
                if (Math.abs(dx) + Math.abs(dy) > 4) moved = true;
                node.x = Math.max(0, Math.min(1400, origin.left + dx));
                node.y = Math.max(0, Math.min(900, origin.top + dy));
                element.style.left = `${node.x}px`;
                element.style.top = `${node.y}px`;
                renderEdges();
            };
            const up = () => {
                element.removeEventListener('pointermove', move);
                element.removeEventListener('pointerup', up);
                if (moved) selectedId = node.id;
            };
            element.addEventListener('pointermove', move);
            element.addEventListener('pointerup', up);
        });
    }

    function renderEdges() {
        const parts = [
            '<defs><marker id="visualIvrArrow" viewBox="0 0 10 10" refX="9" refY="5" '
            + 'markerWidth="6" markerHeight="6" orient="auto-start-reverse">'
            + '<path d="M 0 0 L 10 5 L 0 10 z" fill="#64748b"></path></marker></defs>'
        ];
        graph.edges.forEach((edge) => {
            const source = graph.nodes.find((node) => node.id === edge.source);
            const target = graph.nodes.find((node) => node.id === edge.target);
            if (!source || !target) return;
            const x1 = source.x + 150;
            const y1 = source.y + 34;
            const x2 = target.x;
            const y2 = target.y + 34;
            const bend = Math.max(35, Math.abs(x2 - x1) / 2);
            const path = `M ${x1} ${y1} C ${x1 + bend} ${y1},${x2 - bend} ${y2},${x2} ${y2}`;
            parts.push(`<path class="visual-ivr-edge" d="${path}"></path>`);
            parts.push(`<text class="visual-ivr-edge-label" x="${(x1 + x2) / 2}" `
                + `y="${(y1 + y2) / 2 - 5}">${escapeHtml(edge.sourcePort)}</text>`);
        });
        edgesLayer.innerHTML = parts.join('');
    }

    function input(label, name, value, type = 'text') {
        return `<label>${escapeHtml(label)}<input type="${type}" name="${escapeHtml(name)}" `
            + `value="${escapeHtml(value)}"></label>`;
    }

    function options(values, selected) {
        return values.map((value) =>
            `<option value="${escapeHtml(value)}"${String(value) === String(selected) ? ' selected' : ''}>`
            + `${escapeHtml(value)}</option>`
        ).join('');
    }

    function portRows(node) {
        if (node.type === 'route' || node.type === 'hangup') return '';
        const ports = node.type === 'dtmf'
            ? (node.config.options || []).map((option) => option.digit)
            : ['out'];
        return `<div class="visual-ivr-wide"><strong>Çıkışlar</strong>${ports.map((port) => {
            const edge = graph.edges.find((item) => item.source === node.id && item.sourcePort === port);
            return `<div class="visual-ivr-port"><span>${escapeHtml(port)}`
                + `${edge ? ` → ${escapeHtml(edge.target)}` : ' · bağlı değil'}</span>`
                + `<button class="btn sm" type="button" data-connect-port="${escapeHtml(port)}">`
                + `${edge ? 'Değiştir' : 'Bağla'}</button></div>`;
        }).join('')}</div>`;
    }

    function renderInspector() {
        const node = graph.nodes.find((item) => item.id === selectedId);
        if (!node) {
            inspector.className = 'muted';
            inspector.textContent = 'Düzenlemek için bir düğüm seçin.';
            return;
        }
        inspector.className = '';
        let typed = '';
        if (node.type === 'audio') {
            typed = `<label>Ses kaydı<select name="audioRef"><option value="">Seçin</option>`
                + options(inventory.audio || [], node.config.audioRef)
                + `</select></label><label><input type="checkbox" name="interruptible" `
                + `${node.config.interruptible ? 'checked' : ''}> Tuşlama ile kesilebilir</label>`;
        } else if (node.type === 'dtmf') {
            typed = `<label>Menü ses kaydı<select name="promptAudioRef"><option value="">Sessiz</option>`
                + options(inventory.audio || [], node.config.promptAudioRef)
                + `</select></label>`
                + input('Zaman aşımı (sn)', 'timeoutSeconds', node.config.timeoutSeconds || 5, 'number')
                + input('Deneme sayısı', 'maxAttempts', node.config.maxAttempts || 1, 'number')
                + `<div class="visual-ivr-wide"><strong>DTMF seçenekleri</strong>`
                + (node.config.options || []).map((option, index) =>
                    `<div class="visual-ivr-option"><input data-option-digit="${index}" maxlength="4" `
                    + `value="${escapeHtml(option.digit)}" aria-label="Tuş">`
                    + `<input data-option-label="${index}" value="${escapeHtml(option.label || '')}" `
                    + `placeholder="Etiket"><button class="btn sm danger" type="button" `
                    + `data-remove-option="${index}">×</button></div>`
                ).join('')
                + `<button class="btn sm" type="button" id="visualIvrAddOption">Seçenek ekle</button></div>`;
        } else if (node.type === 'route') {
            const targetType = node.config.targetType || 'extension';
            const targets = targetType === 'queue' ? inventory.queues : inventory.extensions;
            typed = `<label>Hedef türü<select name="targetType">`
                + `<option value="extension"${targetType === 'extension' ? ' selected' : ''}>Dahili</option>`
                + `<option value="queue"${targetType === 'queue' ? ' selected' : ''}>Kuyruk</option>`
                + `</select></label><label>Hedef<select name="targetRef"><option value="">Seçin</option>`
                + options(targets || [], node.config.targetRef)
                + `</select></label>`
                + input('Çalma süresi (sn)', 'ringSeconds', node.config.ringSeconds || 30, 'number');
        }
        inspector.innerHTML = `<form id="visualIvrNodeForm">`
            + input('Başlık', 'label', node.label || labels[node.type])
            + `<label>Tür<input value="${escapeHtml(labels[node.type])}" disabled></label>`
            + typed + portRows(node)
            + `<div class="visual-ivr-actions visual-ivr-wide">`
            + `<button class="btn danger" type="button" id="visualIvrDeleteNode">Düğümü sil</button>`
            + `</div></form>`;
        bindInspector(node);
    }

    function bindInspector(node) {
        const form = document.getElementById('visualIvrNodeForm');
        form.addEventListener('input', (event) => {
            const field = event.target;
            if (!field.name) return;
            if (field.name === 'label') node.label = field.value;
            else if (field.type === 'checkbox') node.config[field.name] = field.checked;
            else if (field.type === 'number') node.config[field.name] = Number(field.value);
            else node.config[field.name] = field.value;
            const card = nodesLayer.querySelector(`[data-node-id="${CSS.escape(node.id)}"]`);
            if (card) card.innerHTML = `<strong>${escapeHtml(node.label || labels[node.type])}</strong>`
                + `<small>${escapeHtml(nodeSummary(node))}</small>`;
        });
        form.addEventListener('change', (event) => {
            if (event.target.name === 'targetType') {
                node.config.targetRef = '';
                renderInspector();
            }
        });
        form.querySelectorAll('[data-option-digit]').forEach((field) => {
            field.addEventListener('change', () => {
                const index = Number(field.dataset.optionDigit);
                const previous = node.config.options[index].digit;
                node.config.options[index].digit = field.value.trim();
                graph.edges.forEach((edge) => {
                    if (edge.source === node.id && edge.sourcePort === previous) {
                        edge.sourcePort = node.config.options[index].digit;
                    }
                });
                render();
            });
        });
        form.querySelectorAll('[data-option-label]').forEach((field) => {
            field.addEventListener('input', () => {
                node.config.options[Number(field.dataset.optionLabel)].label = field.value;
            });
        });
        form.querySelectorAll('[data-remove-option]').forEach((button) => {
            button.addEventListener('click', () => {
                const index = Number(button.dataset.removeOption);
                const digit = node.config.options[index].digit;
                node.config.options.splice(index, 1);
                graph.edges = graph.edges.filter((edge) =>
                    !(edge.source === node.id && edge.sourcePort === digit)
                );
                render();
            });
        });
        document.getElementById('visualIvrAddOption')?.addEventListener('click', () => {
            const used = new Set((node.config.options || []).map((item) => item.digit));
            const digit = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '*', '#']
                .find((item) => !used.has(item)) || '';
            node.config.options.push({ digit, label: '' });
            render();
        });
        form.querySelectorAll('[data-connect-port]').forEach((button) => {
            button.addEventListener('click', () => {
                connectFrom = { node: node.id, port: button.dataset.connectPort };
                setStatus(`${node.label || labels[node.type]} / ${connectFrom.port}: hedef düğümü seçin`);
                render();
            });
        });
        document.getElementById('visualIvrDeleteNode').addEventListener('click', () => {
            if (!confirm('Bu düğüm ve bağlantıları silinsin mi?')) return;
            graph.nodes = graph.nodes.filter((item) => item.id !== node.id);
            graph.edges = graph.edges.filter((edge) => edge.source !== node.id && edge.target !== node.id);
            selectedId = '';
            render();
        });
    }

    function connectTo(targetId) {
        graph.edges = graph.edges.filter((edge) =>
            !(edge.source === connectFrom.node && edge.sourcePort === connectFrom.port)
        );
        graph.edges.push({
            id: `edge-${Date.now()}-${counter++}`,
            source: connectFrom.node,
            target: targetId,
            sourcePort: connectFrom.port,
            targetPort: 'in'
        });
        selectedId = targetId;
        connectFrom = null;
        setStatus('Bağlantı oluşturuldu');
        render();
    }

    function addNode(type) {
        if (type === 'start' && graph.nodes.some((node) => node.type === 'start')) {
            Astera.toast('Akışta yalnızca bir Başlangıç olabilir', true);
            return;
        }
        const id = `${type}-${Date.now().toString(36)}-${counter++}`;
        const config = type === 'audio' ? { audioRef: '', interruptible: false }
            : type === 'dtmf' ? {
                promptAudioRef: '', timeoutSeconds: 5, maxAttempts: 1,
                options: [{ digit: '1', label: 'Seçenek 1' }]
            }
            : type === 'route' ? { targetType: 'extension', targetRef: '', ringSeconds: 30 }
            : {};
        graph.nodes.push({
            id, type, label: labels[type],
            x: 80 + (graph.nodes.length % 4) * 180,
            y: 80 + Math.floor(graph.nodes.length / 4) * 130,
            config
        });
        selectedId = id;
        render();
    }

    async function refreshProjects(selectId = '') {
        const response = await Astera.post('visual_ivr_projects');
        projects = response.projects || [];
        inventory = response.inventory || inventory;
        projectSelect.innerHTML = '<option value="">Proje seçin</option>'
            + projects.map((project) => `<option value="${project.project_id}">`
                + `${escapeHtml(project.project_name)}`
                + `${project.latest_version ? ` · v${project.latest_version}` : ''}</option>`).join('');
        if (selectId) projectSelect.value = String(selectId);
        setStatus(projects.length ? 'Bir proje seçin veya yeni proje oluşturun' : 'İlk projenizi oluşturun');
    }

    async function loadProject() {
        const project = currentProject();
        if (!project) {
            blankGraph();
            setStatus('Proje seçilmedi');
            return;
        }
        if (!Number(project.latest_version || 0)) {
            blankGraph();
            setStatus(`${project.project_name}: henüz kaydedilmiş sürüm yok`);
            return;
        }
        setStatus('Sürüm yükleniyor…');
        const response = await Astera.post('visual_ivr_version_load', { project_id: project.project_id });
        graph = response.result.graph;
        inventory = response.inventory || inventory;
        latestVersion = Number(response.result.version.version_number || 0);
        selectedId = graph.nodes[0]?.id || '';
        setStatus(`${project.project_name} · v${latestVersion} yüklendi`);
        render();
    }

    async function validateGraph() {
        const response = await Astera.post('visual_ivr_validate', { graph: JSON.stringify(graph) });
        const validation = response.validation;
        const text = validation.ok
            ? 'Akış geçerli. Yayınlama öncesi kontroller başarılı.'
            : validation.errors.map((error) => `• ${error}`).join('\n');
        showOutput(validation.ok ? 'Doğrulama başarılı' : 'Doğrulama hataları', text);
        setStatus(validation.ok ? 'Doğrulama başarılı' : `${validation.errors.length} doğrulama hatası`, !validation.ok);
        return validation.ok;
    }

    document.querySelectorAll('[data-add-node]').forEach((button) => {
        button.addEventListener('click', () => addNode(button.dataset.addNode));
    });
    canvas.addEventListener('click', () => {
        if (connectFrom) {
            connectFrom = null;
            setStatus('Bağlantı işlemi iptal edildi');
        }
    });
    projectSelect.addEventListener('change', () => loadProject().catch(handleError));
    document.getElementById('visualIvrNewProject').addEventListener('click', async () => {
        const name = prompt('Yeni proje adı');
        if (!name) return;
        try {
            const response = await Astera.post('visual_ivr_project_create', { name });
            await refreshProjects(response.project.project_id);
            blankGraph();
            setStatus(`${response.project.project_name}: yeni proje hazır`);
        } catch (error) {
            handleError(error);
        }
    });
    document.getElementById('visualIvrRename').addEventListener('click', async () => {
        const project = currentProject();
        if (!project) return Astera.toast('Önce proje seçin', true);
        const name = prompt('Proje adı', project.project_name);
        if (!name) return;
        try {
            await Astera.post('visual_ivr_project_update', { project_id: project.project_id, name });
            await refreshProjects(project.project_id);
            setStatus('Proje adı güncellendi');
        } catch (error) {
            handleError(error);
        }
    });
    document.getElementById('visualIvrSave').addEventListener('click', async () => {
        const project = currentProject();
        if (!project) return Astera.toast('Önce proje seçin', true);
        const title = prompt('Sürüm notu (isteğe bağlı)', '');
        if (title === null) return;
        try {
            const response = await Astera.post('visual_ivr_version_save', {
                project_id: project.project_id,
                title,
                graph: JSON.stringify(graph)
            });
            latestVersion = Number(response.version.version_number);
            await refreshProjects(project.project_id);
            setStatus(`v${latestVersion} değiştirilemez sürüm olarak kaydedildi`);
            Astera.toast(`Visual IVR v${latestVersion} kaydedildi`);
        } catch (error) {
            handleError(error);
        }
    });
    document.getElementById('visualIvrValidate').addEventListener('click', () =>
        validateGraph().catch(handleError)
    );
    document.getElementById('visualIvrPreview').addEventListener('click', async () => {
        const project = currentProject();
        if (!project) return Astera.toast('Önce proje seçin', true);
        try {
            const response = await Astera.post('visual_ivr_preview', {
                project_id: project.project_id,
                version_number: latestVersion + 1,
                asterisk_version: document.getElementById('visualIvrAsterisk').value,
                graph: JSON.stringify(graph)
            });
            showOutput(
                `${response.preview.target} · ${response.preview.entry_context}`,
                response.preview.dialplan
            );
            setStatus('Dialplan önizlemesi üretildi; santrale uygulanmadı');
        } catch (error) {
            handleError(error);
        }
    });
    document.getElementById('visualIvrOutputClose').addEventListener('click', () => {
        outputCard.hidden = true;
    });

    function handleError(error) {
        setStatus(error.message || 'İşlem başarısız', true);
        Astera.toast(error.message || 'İşlem başarısız', true);
    }

    blankGraph();
    refreshProjects().catch(handleError);
})();
