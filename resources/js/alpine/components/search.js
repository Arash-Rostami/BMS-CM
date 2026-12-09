const DEFAULT_BREADCRUMB = {
    purchaseRequest: { state: 'upcoming', label: 'Purchase Request' },
    proformaInvoice: { state: 'upcoming', label: 'Proforma Invoice' },
    purchaseOrder: { state: 'upcoming', label: 'Purchase Order' },
    registeredOrder: { state: 'upcoming', label: 'Registered Order' },
    bankProfile: { state: 'upcoming', label: 'Bank Profile' },
    payment: { state: 'upcoming', label: 'Payment' },
    shipment: { state: 'upcoming', label: 'Shipment' },
    custom: { state: 'upcoming', label: 'Custom' }
};

const CIRCUMFERENCE = 2 * Math.PI * 16;
const CIRCUMFERENCE_L = 2 * Math.PI * 22;

const buildStages = (b) => {
    const entries = Object.entries(b);
    const max = entries.length - 1;
    return entries.map(([key, { state, label }], i) => ({
        key, state, label, isLast: i === max
    }));
};

const DEFAULT_STAGES = buildStages(DEFAULT_BREADCRUMB);

const foldDigit = (c) => {
    const code = c.charCodeAt(0);
    if (code >= 0x6F0 && code <= 0x6F9) return String(code - 0x6F0);
    if (code >= 0x660 && code <= 0x669) return String(code - 0x660);
    return c;
};

const normalize = (s) => {
    let t = '';
    const map = [];
    for (let i = 0; i < s.length; i++) {
        const c = foldDigit(s[i]);
        if (/[-\s_/]/.test(c)) continue;
        const lower = c.toLowerCase();
        t += lower;
        for (let k = 0; k < lower.length; k++) map.push(i);
    }
    return { t, map };
};

const GROUP_ORDER =['best', 'deal', 'unregistered', 'other'];
const DEAL_CAP = 12;
const MISMATCH_KINDS = ['contract', 'currency', 'seller', 'buyer', 'incoterms'];
const LINK_TYPES = ['purchaseRequest', 'proformaInvoice', 'purchaseOrder'];
const DETACH_CONFIRM_MS = 4000;
const AUDIT_CHECKS = ['indirect', 'orphan', 'mismatch'];
const AUDIT_CHECK_KEY = 'search_audit_check';

const NO_HITS = { results: [], truncated: false, groupsTruncated: [], byUser: null, searchError: false };
const NO_CHAIN = { chain: [], reference: null, anchorDetails: [], registerUrl: null, chainError: false, chainMissing: false };
const NO_LINK_SEARCH = { linkOpen: false, linkQuery: '', linkResults: [], linkSearching: false };
const NO_AUDIT = {
    auditRows: [], auditTruncated: false, auditCapped: false, auditWindowEnded: false, auditChecked: [],
    auditUnavailable: false, auditForbidden: false, auditDone: false, auditStale: false, auditError: false
};

const getChain = (result, signal) => axios.get('/api/search/chain', {
    params: { type: result.type, id: result.id },
    signal
});

const HIDDEN = '[hidden],[style*="display: none"]';
const visibleCards = (root) => [...root.querySelectorAll('[data-card]')].filter(c => !c.closest?.(HIDDEN));

const arm = (self, prop, key) => {
    self.cancelDetach();
    self[prop] = key;
    self._detachTimer = setTimeout(() => self.cancelDetach(), DETACH_CONFIRM_MS);
};

const readAuditCheck = () => {
    try {
        const saved = localStorage.getItem(AUDIT_CHECK_KEY);
        return AUDIT_CHECKS.includes(saved) ? saved : AUDIT_CHECKS[0];
    } catch {
        return AUDIT_CHECKS[0];
    }
};

export default function search() {
    return {
        searchQuery: '',
        isSearching: false,
        results: [],
        truncated: false,
        groupsTruncated: [],
        selectedResult: null,
        byUser: null,
        chain: [],
        reference: null,
        anchorDetails: [],
        registerUrl: null,
        chainLoading: false,
        chainError: false,
        chainMissing: false,
        historyOpen: {},
        historyRows: {},
        breadcrumb: DEFAULT_BREADCRUMB,
        C: CIRCUMFERENCE,
        Cl: CIRCUMFERENCE_L,
        canLink: false,
        linkTypes: [],
        linkStatuses: {},
        linkStatusLabels: {},
        linkRoId: null,
        linkOpen: false,
        linkType: LINK_TYPES[0],
        linkQuery: '',
        linkResults: [],
        linkSearching: false,
        linkBusy: false,
        linkMessage: null,
        pendingDetach: null,
        pendingAttach: null,
        auditChecks: AUDIT_CHECKS,
        auditOpen: false,
        auditCheck: readAuditCheck(),
        auditRows: [],
        auditTruncated: false,
        auditLimit: null,
        auditCapped: false,
        auditWindowEnded: false,
        auditChecked: [],
        auditLoading: false,
        auditDone: false,
        auditStale: false,
        auditUnavailable: false,
        auditForbidden: false,
        auditError: false,
        auditVisited: null,

        _auditCtrl: null,
        _focusPending: false,
        _cachedStages: DEFAULT_STAGES,
        _searchCtrl: null,
        _chainCtrl: null,
        _linkCtrl: null,
        _detachTimer: null,
        _historyCtrls: {},
        _focusKey: null,

        runTyped() {
            if (!this._pendingInput) return;
            this._pendingInput = false;
            return this.performSearch();
        },

        invalidateSearch() {
            this._pendingInput = true;
            const wasAudit = this.auditOpen;
            this.closeAudit();
            if (wasAudit && this.selectedResult !== null) this.clearSelected();
            this.resetLink();
            if (this._searchCtrl) this._searchCtrl.abort();
            Object.assign(this, NO_HITS);
            this.isSearching = this.searchQuery.trim().length >= 2;
        },

        async performSearch() {
            if (this._searchCtrl) this._searchCtrl.abort();
            if (this.auditOpen) {
                this.isSearching = false;
                return;
            }
            this._resultsStale = false;
            this.clearSelected();

            if (this.searchQuery.trim().length < 2) {
                Object.assign(this, NO_HITS, { selectedResult: null, isSearching: false });
                return;
            }

            this.isSearching = true;
            this.searchError = false;
            this.selectedResult = null;
            Object.assign(this, NO_CHAIN);
            this._searchCtrl = new AbortController();
            const ctrl = this._searchCtrl;
            const q = this.searchQuery.trim();

            try {
                const r = await axios.get('/api/search/spotlight', {
                    params: { q: this.searchQuery },
                    signal: ctrl.signal
                });

                if (q !== this.searchQuery.trim()) return;

                this.results = r.data?.results || [];
                this.truncated = !!r.data?.truncated;
                this.groupsTruncated = r.data?.groups_truncated || [];
                this.byUser = r.data?.by_user || null;
            } catch (e) {
                if (ctrl.signal.aborted) return;
                this.results = [];
                this.truncated = false;
                this.groupsTruncated = [];
                this.searchError = true;
            } finally {
                if (!ctrl.signal.aborted) {
                    this.isSearching = false;
                }
            }
        },

        async selectResult(result) {
            if (this._chainCtrl) this._chainCtrl.abort();

            this.resetHistory();
            if (this.selectedResult === null) this.auditVisited = null;
            if (this.selectedResult === null && result) this._focusKey = result.type + ':' + result.id;
            this.selectedResult = result;
            Object.assign(this, NO_CHAIN);
            this.resetLink();
            this.$nextTick?.(() => this.$refs?.chainBox?.focus());

            if (!result || !result.type || !result.id) return;

            this.chainLoading = true;
            this._chainCtrl = new AbortController();
            const ctrl = this._chainCtrl;

            try {
                const r = await getChain(result, ctrl.signal);

                this.applyChain(r.data);
            } catch (e) {
                if (ctrl.signal.aborted) return;
                this.chain = [];
                this.chainError = true;
            } finally {
                if (!ctrl.signal.aborted) {
                    this.chainLoading = false;
                }
            }
        },

        applyChain(data) {
            this.chainLoading = false;
            this.chainMissing = !!data && !data.anchor;
            this.chainError = this.chainMissing;
            this.chain = data?.chain || [];
            this.reference = data?.reference || null;
            this.anchorDetails = data?.anchor?.details || [];
            this.registerUrl = data?.register_url || null;
            this.linkTypes = (data?.link_types || []).filter(t => LINK_TYPES.includes(t));
            this.linkStatuses = data?.link_statuses || {};
            this.linkStatusLabels = data?.link_status_labels || {};
            this.canLink = data?.can_link === true && this.linkTypes.length > 0;

            if (this.linkRoId && data?.reference?.id !== this.linkRoId) this.dropPin();

            if (data?.breadcrumb) {
                this.breadcrumb = data.breadcrumb;
                this._cachedStages = buildStages(this.breadcrumb);
            }
        },

        async refreshChain() {
            const result = this.selectedResult;
            if (!result?.type || !result?.id) return;

            if (this._chainCtrl) this._chainCtrl.abort();
            this._chainCtrl = new AbortController();
            const ctrl = this._chainCtrl;

            try {
                const { data } = await getChain(result, ctrl.signal);

                this.chain = [];
                await this.$nextTick?.();
                if (ctrl.signal.aborted) return;
                this.applyChain(data);
            } catch (e) {
                if (ctrl.signal.aborted) return;
                this.chainError = true;
                this.canLink = false;
            }
        },

        resetLink() {
            if (this._linkCtrl) this._linkCtrl.abort();
            clearTimeout(this._detachTimer);
            Object.assign(this, NO_LINK_SEARCH);
            this.linkType = LINK_TYPES[0];
            this.linkBusy = false;
            this.linkMessage = null;
            this.cancelDetach();
            this.linkRoId = null;
            this.linkTypes = [];
            this.linkStatuses = {};
            this.linkStatusLabels = {};
            this.canLink = false;
        },

        dropPin() {
            if (this._linkCtrl) this._linkCtrl.abort();
            clearTimeout(this._detachTimer);
            Object.assign(this, NO_LINK_SEARCH);
            this.cancelDetach();
            this.linkRoId = null;
        },

        toggleLink() {
            this.linkOpen = !this.linkOpen;
            this.linkMessage = null;
            this.cancelDetach();
            if (!this.linkOpen) {
                this.linkRoId = null;
                return this.invalidateLink();
            }
            this.linkRoId = this.reference?.id ?? null;
            if (!this.linkTypes.includes(this.linkType)) this.linkType = this.linkTypes[0] ?? '';
            this.$nextTick?.(() => this.$refs?.linkInput?.focus());
        },

        closeLink() {
            this.linkOpen = false;
            this.linkRoId = null;
            this.invalidateLink();
            this.$nextTick?.(() => this.$refs?.linkBtn?.focus());
        },

        invalidateLink() {
            if (this._linkCtrl) this._linkCtrl.abort();
            this.linkResults = [];
            this.linkSearching = this.linkOpen && this.linkQuery.trim().length >= 2;
        },

        async searchLink() {
            if (this._linkCtrl) this._linkCtrl.abort();

            const q = this.linkQuery.trim();
            if (!this.linkOpen || q.length < 2) {
                this.linkResults = [];
                this.linkSearching = false;
                return;
            }

            this.linkSearching = true;
            this._linkCtrl = new AbortController();
            const ctrl = this._linkCtrl;

            try {
                const r = await axios.get('/api/search/spotlight', {
                    params: { q: this.linkQuery, type: this.linkType },
                    signal: ctrl.signal
                });

                if (ctrl.signal.aborted || q !== this.linkQuery.trim()) return;

                this.linkResults = r.data?.results || [];
            } catch (e) {
                if (ctrl.signal.aborted) return;
                this.linkResults = [];
            } finally {
                if (!ctrl.signal.aborted) this.linkSearching = false;
            }
        },

        linkCandidates() {
            const taken = new Set(this.directIds(this.linkType));
            const pool = this.linkResults.flatMap(r => [r, ...(r.matched || [])]);
            const seen = new Set();

            return pool.filter(r => {
                if (r.type !== this.linkType || taken.has(r.id) || seen.has(r.id)) return false;
                const allowed = this.linkStatuses[r.type];
                if (allowed?.length && !allowed.includes(r.status_en)) return false;
                seen.add(r.id);
                return true;
            });
        },

        directIds(type) {
            return (this.chain.find(e => e.key === type)?.records || [])
                .filter(r => r.tag === 'direct')
                .map(r => r.id);
        },

        canDetach(entry, rec) {
            return this.canLink && this.linkTypes.includes(entry.key) && rec.tag === 'direct';
        },

        canAttach(entry, rec) {
            if (!this.canLink || !this.linkTypes.includes(entry.key) || rec.tag !== 'indirect') return false;
            const allowed = this.linkStatuses[entry.key];
            const status = rec.statuses?.[0];
            return !allowed?.length || (status?.live === true && allowed.includes(status.en));
        },

        attachNeeds(entry, rec) {
            const inScope = this.canLink && this.linkTypes.includes(entry.key) && rec.tag === 'indirect';
            const allowed = this.linkStatuses[entry.key] || [];
            if (!inScope || this.canAttach(entry, rec) || allowed.includes(rec.statuses?.[0]?.en)) return '';

            return allowed.map(s => this.linkStatusLabels[s] || s).join(' / ');
        },

        attach(type, rec, ev) {
            if (ev?.detail > 1) return;
            const key = type + ':' + rec.id;

            if (this.pendingAttach !== key) return arm(this, 'pendingAttach', key);

            this.cancelDetach();
            this.linkRoId = this.reference?.id ?? null;
            return this.link('attach', type, rec.id);
        },

        async link(action, type, id) {
            const roId = this.linkRoId;
            if (this.linkBusy || !this.canLink || !roId) return;

            const anchor = this.selectedResult;
            this.linkBusy = true;
            this.linkMessage = null;
            let done = false;

            try {
                await axios.post('/api/search/link', { action, ro_id: roId, type, id });
                if (this.selectedResult === null && !this.auditOpen && this.searchQuery.trim().length >= 2) this.performSearch();
                else this._resultsStale = true;
                this.markAuditStale();
                if (this.auditOpen && this.selectedResult === null) this.loadAudit(this.auditCheck);
                if (this.selectedResult !== anchor) return;

                done = true;
                this.linkOpen = false;
                this.linkQuery = '';
                this.linkResults = [];
                this.linkMessage = { ok: true, kind: action };
                await this.refreshChain();
                await this.refreshHistory(roId);
            } catch (e) {
                if (this.selectedResult !== anchor) return;
                this.linkMessage = { ok: false, text: e.response?.data?.message || '' };
                await this.refreshChain();
                if (this.selectedResult === anchor) this.showLinkMessage();
            } finally {
                if (this.selectedResult === anchor) {
                    this.linkBusy = false;
                    if (done) {
                        this.linkRoId = null;
                        this.$nextTick?.(() => this.restoreLinkFocus());
                    }
                }
            }
        },

        showLinkMessage() {
            const el = this.$refs?.linkMsg;
            el?.scrollIntoView?.({ block: 'nearest' });
            el?.focus?.({ preventScroll: true });
        },

        restoreLinkFocus() {
            const btn = this.$refs?.linkBtn;
            const usable = btn && this.canLink && !btn.disabled && btn.offsetParent !== null;
            (usable ? btn : this.$refs?.chainBox)?.focus();
        },

        async refreshHistory(roId) {
            const k = 'registeredOrder:' + roId;
            const wasOpen = !!this.historyOpen[k];

            this._historyCtrls[k]?.abort();
            delete this._historyCtrls[k];
            delete this.historyRows[k];
            this.historyOpen[k] = false;

            if (wasOpen) await this.toggleHistory({ id: roId }, 'registeredOrder');
        },

        detach(type, rec, ev) {
            if (ev?.detail > 1) return;
            const key = type + ':' + rec.id;

            if (this.pendingDetach !== key) {
                arm(this, 'pendingDetach', key);
                if (!this.linkOpen) this.linkRoId = this.reference?.id ?? null;
                return;
            }

            this.cancelDetach();
            return this.link('detach', type, rec.id);
        },

        cancelDetach() {
            clearTimeout(this._detachTimer);
            this.pendingDetach = null;
            this.pendingAttach = null;
        },

        openAudit() {
            if (this.selectedResult !== null) this.clearSelected();
            if (this.auditOpen) return;
            this.auditOpen = true;
            return this.loadAudit(this.auditCheck);
        },

        closeAudit(keepVisited = false) {
            if (!this.auditOpen) return;
            this.auditOpen = false;
            if (this._auditCtrl) this._auditCtrl.abort();
            Object.assign(this, NO_AUDIT, { auditLoading: false }, keepVisited ? {} : { auditVisited: null });
        },

        leaveAudit() {
            this.closeAudit(true);
            if (this.selectedResult === null && !this.results.length && this.searchQuery.trim().length >= 2) this.performSearch();
        },

        toggleAudit() {
            return this.auditOpen ? this.closeAudit() : this.openAudit();
        },

        showSearch() {
            this.closeAudit();
            if (this.selectedResult !== null) this.clearSelected();
            this.$nextTick?.(() => this.$refs?.searchInput?.focus());
        },

        setAuditCheck(check) {
            if (!AUDIT_CHECKS.includes(check)) return;
            this.auditCheck = check;
            try { localStorage.setItem(AUDIT_CHECK_KEY, check); } catch {}
            return this.loadAudit(check);
        },

        markAuditStale() {
            this.auditStale = true;
            this.auditDone = false;
            this.auditRows = [];
        },

        async loadAudit(check) {
            if (this._auditCtrl) this._auditCtrl.abort();

            Object.assign(this, NO_AUDIT);
            this.auditLoading = true;
            this._auditCtrl = new AbortController();
            const ctrl = this._auditCtrl;

            try {
                const r = await axios.get('/api/search/audit', {
                    params: { check },
                    signal: ctrl.signal
                });
                if (ctrl.signal.aborted) return;

                this.auditRows = r.data?.rows || [];
                this.auditTruncated = !!r.data?.truncated;
                this.auditLimit = r.data?.limit ?? null;
                this.auditCapped = !!r.data?.capped;
                this.auditWindowEnded = !!r.data?.window_ended;
                this.auditChecked = r.data?.checked || [];
                this.auditUnavailable = !!r.data?.unavailable;
                this.auditDone = true;
                if (this._focusPending) this.$nextTick?.(() => this.restoreFocus());
            } catch (e) {
                if (ctrl.signal.aborted) return;
                if (e.response?.status === 403) Object.assign(this, { auditUnavailable: true, auditForbidden: true, auditDone: true });
                else this.auditError = true;
            } finally {
                if (!ctrl.signal.aborted) this.auditLoading = false;
            }
        },

        auditGroups() {
            if (this.auditCheck !== 'orphan') {
                return this.auditRows.map(row => ({
                    key: row.type + ':' + row.id,
                    head: row,
                    open: row,
                    items: row.records || [],
                    more: row.more || 0,
                    count: (row.records || []).length + (row.more || 0)
                }));
            }

            const groups = new Map();
            for (const row of this.auditRows) {
                if (!groups.has(row.type)) {
                    groups.set(row.type, { key: row.type, head: { name: row.label, icon: row.icon, color: row.color }, open: null, items: [], more: 0 });
                }
                groups.get(row.type).items.push(row);
            }

            return [...groups.values()].map(g => ({ ...g, count: g.items.length }));
        },

        openAuditStrip(group, rec) {
            return this.openAuditRow(group.open || rec, rec.type + ':' + rec.id);
        },

        openAuditRow(row, key = row.type + ':' + row.id) {
            if (this._searchCtrl) this._searchCtrl.abort();
            this._pendingInput = false;
            Object.assign(this, NO_HITS, { isSearching: false });
            this.searchQuery = row.identifier || row.name || '';
            const opened = this.selectResult({
                type: row.type,
                id: row.id,
                title: row.name || row.identifier,
                subtitle: row.label,
                icon: row.icon,
                color: row.color,
                theme: row.theme,
                url: row.url
            });
            this._focusKey = this.auditVisited = key;
            this.$dispatch?.('lp-tab', 'search');
            return opened;
        },

        clearSelected() {
            if (this._chainCtrl) this._chainCtrl.abort();
            this.resetHistory();
            this.resetLink();
            this.selectedResult = null;
            Object.assign(this, NO_CHAIN);
            this.chainLoading = false;
            if (this.auditOpen && this.auditStale) this.loadAudit(this.auditCheck);
        },

        closeSelected() {
            this.clearSelected();
            if ((this._resultsStale || !this.results.length) && this.searchQuery.trim().length >= 2) this.performSearch();
            this.$nextTick?.(() => this.restoreFocus(false));
        },

        restoreFocus(final = true) {
            const card = visibleCards(this.$root).find(c => c.dataset.key === this._focusKey);
            if (card) {
                this._focusPending = false;
                card.focus();
                card.scrollIntoView?.({ block: 'center' });
                return;
            }
            if (!final && this.auditOpen && this.auditLoading) {
                this._focusPending = true;
                return;
            }
            this._focusPending = false;
            this.$refs?.searchInput?.focus();
        },

        clearSearch() {
            if (this._searchCtrl) this._searchCtrl.abort();
            this.searchQuery = '';
            Object.assign(this, NO_HITS, { isSearching: false });
            this.clearSelected();
            this.$refs?.searchInput?.focus();
        },

        groups() {
            return GROUP_ORDER.map(key => {
                const all = this.results.filter(r => r.group === key);
                const isDeal = key === 'deal';
                return {
                    key,
                    items: isDeal ? all.slice(0, DEAL_CAP) : all,
                    more: this.groupsTruncated.includes(key) || (isDeal && (all.length > DEAL_CAP || this.truncated))
                };
            }).filter(g => g.items.length);
        },

        marks(text) {
            const s = String(text ?? '');
            const q = normalize(this.searchQuery).t;
            const n = normalize(s);
            const out = [];
            let from = 0;
            let at = 0;

            while (q && (at = n.t.indexOf(q, at)) !== -1) {
                const start = Math.max(n.map[at], from);
                const end = n.map[at + q.length - 1] + 1;
                if (start > from) out.push({ t: s.slice(from, start), m: false });
                out.push({ t: s.slice(start, end), m: true });
                from = end;
                at += q.length;
            }

            if (from < s.length) out.push({ t: s.slice(from), m: false });
            return out.length ? out : [{ t: s, m: false }];
        },

        choice(str, n, displayCount = n) {
            const parts = str.split('|');
            return (n === 1 ? parts[0] : parts[1] ?? parts[0]).replace(':n', displayCount);
        },

        summary() {
            const recs = this.chain.flatMap(s => s.records);
            const indirect = recs.filter(r => r.tag === 'indirect').length;
            const mismatches = MISMATCH_KINDS
                .map(kind => ({ kind, n: recs.filter(r => r.mismatch && kind in r.mismatch).length }))
                .filter(m => m.n);

            return {
                stages: this.chain.filter(s => s.attached).length,
                total: this.chain.length,
                records: this.chain.reduce((n, s) => n + (s.count ?? s.records.length), 0),
                indirect,
                mismatches,
                consistent: !indirect && !mismatches.length && !this.chain.some(s => s.truncated)
            };
        },

        resetHistory() {
            Object.values(this._historyCtrls).forEach(c => c.abort());
            this._historyCtrls = {};
            this.historyOpen = {};
            this.historyRows = {};
        },

        async toggleHistory(rec, key) {
            const k = key + ':' + rec.id;
            this.historyOpen[k] = !this.historyOpen[k];

            const cur = this.historyRows[k];
            if (!this.historyOpen[k] || (cur !== undefined && cur !== false)) return;

            this.historyRows[k] = null;
            const ctrl = new AbortController();
            this._historyCtrls[k] = ctrl;

            try {
                const r = await axios.get('/api/search/history', {
                    params: { type: key, id: rec.id },
                    signal: ctrl.signal
                });

                this.historyRows[k] = r.data?.rows || [];
            } catch (e) {
                if (ctrl.signal.aborted) return;
                this.historyRows[k] = false;
            }
        },

        moveFocus(dir) {
            const cards = visibleCards(this.$root);
            cards.at((cards.indexOf(this.$el) + dir) % cards.length)?.focus();
        },

        getOffset(p) {
            return this.C * (1 - p / 100);
        },

        getOffsetL(p) {
            return this.Cl * (1 - p / 100);
        },

        breadcrumbStages() {
            return this._cachedStages;
        }
    };
}
