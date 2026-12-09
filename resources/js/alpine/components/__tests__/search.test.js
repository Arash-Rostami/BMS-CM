import { describe, expect, test, vi, beforeEach } from 'vitest'
import search from '../search.js'

const makeComponent = () => {
    const c = search()
    c.$watch = vi.fn()
    return c
}

const okResponse = (data) => ({ data })

beforeEach(() => {
    vi.restoreAllMocks()
    globalThis.axios = { get: vi.fn() }
    localStorage.clear()
})

describe('search rings', () => {
    test('the stroke offsets map progress 0-100 onto the ring circumference', () => {
        const c = makeComponent()

        expect(c.getOffset(0)).toBeCloseTo(2 * Math.PI * 16)
        expect(c.getOffset(100)).toBe(0)
        expect(c.getOffset(50)).toBeCloseTo(Math.PI * 16)

        expect(c.getOffsetL(0)).toBeCloseTo(2 * Math.PI * 22)
        expect(c.getOffsetL(100)).toBe(0)
    })
})

describe('search.breadcrumbStages', () => {
    test('defaults to the 8-stage pipeline with isLast on the last stage only', () => {
        const c = makeComponent()

        const stages = c.breadcrumbStages()

        expect(stages).toHaveLength(8)
        expect(stages.map(s => s.key)).toEqual([
            'purchaseRequest', 'proformaInvoice', 'purchaseOrder', 'registeredOrder',
            'bankProfile', 'payment', 'shipment', 'custom',
        ])
        expect(stages.at(-1).isLast).toBe(true)
        expect(stages.filter(s => s.isLast)).toHaveLength(1)
        expect(stages[0]).toMatchObject({ state: 'upcoming', label: 'Purchase Request' })
    })
})

describe('search audit', () => {
    const rows = [{ type: 'registeredOrder', id: 4, identifier: 'RO-4', records: [{ type: 'purchaseRequest', id: 1, identifier: 'PR-1', kinds: [] }], more: 0 }]

    test('a strip under an order opens the order while an orphan strip opens the record itself', () => {
        const c = makeComponent()
        c.selectResult = vi.fn()
        const order = { type: 'registeredOrder', id: 4, name: 'RO-4', label: 'Registered Order', icon: 'document-check', color: 'green', theme: 't', url: '/ro/4' }
        const child = { type: 'purchaseOrder', id: 8, name: 'PO-8', kinds: [] }
        const orphan = { type: 'purchaseRequest', id: 9, name: 'PR-9', label: 'Purchase Request', icon: 'shopping-cart', color: 'blue', theme: 'b', url: '/pr/9' }

        c.openAuditStrip({ open: order }, child)
        c.openAuditStrip({ open: null }, orphan)

        expect(c.selectResult).toHaveBeenNthCalledWith(1, expect.objectContaining({ type: 'registeredOrder', id: 4, url: '/ro/4', title: 'RO-4' }))
        expect(c.selectResult).toHaveBeenNthCalledWith(2, expect.objectContaining({ type: 'purchaseRequest', id: 9, url: '/pr/9' }))
    })

    test('the mode switch opens the audit once and switching back closes and aborts it', async () => {
        const c = makeComponent()
        let aborted = false
        axios.get.mockImplementationOnce((url, { signal }) => new Promise(() => signal.addEventListener('abort', () => { aborted = true })))

        c.openAudit()
        c.openAudit()

        expect(c.auditOpen).toBe(true)
        expect(axios.get).toHaveBeenCalledTimes(1)

        c.showSearch()

        expect(c.auditOpen).toBe(false)
        expect(c.auditLoading).toBe(false)
        expect(aborted).toBe(true)
    })

    test('typing while in audit mode returns to search mode', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows, truncated: false }))
        await c.openAudit()
        c.searchQuery = 'abc'

        c.invalidateSearch()

        expect(c.auditOpen).toBe(false)
        expect(c.isSearching).toBe(true)
    })

    test('refresh reloads the current check', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows, truncated: false }))
        await c.toggleAudit()
        c.auditStale = true

        await c.loadAudit(c.auditCheck)

        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(c.auditStale).toBe(false)
    })

    test('the chosen check is remembered and restored only when valid', () => {
        localStorage.clear()
        const first = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows: [] }))
        first.setAuditCheck('mismatch')

        expect(localStorage.getItem('search_audit_check')).toBe('mismatch')
        expect(makeComponent().auditCheck).toBe('mismatch')

        localStorage.setItem('search_audit_check', 'bogus')
        expect(makeComponent().auditCheck).toBe('indirect')
    })

    test('stores the server limit', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValueOnce(okResponse({ rows: [], limit: 30 }))

        await c.toggleAudit()

        expect(c.auditLimit).toBe(30)
    })

    test('orphan rows group by type, keep newest-first order and count', () => {
        const c = makeComponent()
        c.auditCheck = 'orphan'
        c.auditRows = [
            { type: 'purchaseRequest', id: 9, label: 'Purchase Request', icon: 'shopping-cart', color: 'blue' },
            { type: 'purchaseOrder', id: 7, label: 'Purchase Order', icon: 'shopping-bag', color: 'yellow' },
            { type: 'purchaseRequest', id: 3, label: 'Purchase Request', icon: 'shopping-cart', color: 'blue' },
        ]

        const groups = c.auditGroups()

        expect(groups.map(g => g.key)).toEqual(['purchaseRequest', 'purchaseOrder'])
        expect(groups[0].items.map(i => i.id)).toEqual([9, 3])
        expect(groups[0].count).toBe(2)
        expect(groups[0].open).toBeNull()
        expect(groups[0].head).toMatchObject({ name: 'Purchase Request', icon: 'shopping-cart' })
    })

    test('indirect and mismatch rows become one card per order with its records and the overflow', () => {
        const c = makeComponent()
        c.auditCheck = 'mismatch'
        c.auditRows = [{ type: 'registeredOrder', id: 4, records: [{ type: 'purchaseOrder', id: 1 }], more: 2 }]

        const [group] = c.auditGroups()

        expect(group.key).toBe('registeredOrder:4')
        expect(group.open).toBe(c.auditRows[0])
        expect(group.items).toHaveLength(1)
        expect(group.more).toBe(2)
        expect(group.count).toBe(3)
    })

    test('keeps the capped, window-ended and checked state from the response', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValueOnce(okResponse({ rows, capped: true, window_ended: true, truncated: true, checked: ['Purchase Request', 'Registered Order'] }))

        await c.toggleAudit()

        expect(c.auditCapped).toBe(true)
        expect(c.auditWindowEnded).toBe(true)
        expect(c.auditChecked).toEqual(['Purchase Request', 'Registered Order'])

        axios.get.mockResolvedValueOnce(okResponse({ rows: [], capped: false, window_ended: false, truncated: false, checked: [] }))
        await c.loadAudit('orphan')
        expect(c.auditCapped).toBe(false)
        expect(c.auditWindowEnded).toBe(false)
    })

    test('a link that succeeds after the user returned to the audit panel reloads it at once', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows, truncated: false }))
        await c.toggleAudit()
        c.canLink = true
        c.linkRoId = 4
        c.selectedResult = { type: 'registeredOrder', id: 4 }
        c.refreshChain = vi.fn()
        c.refreshHistory = vi.fn()
        axios.post = vi.fn().mockImplementation(async () => {
            c.selectedResult = null
            return okResponse({ ok: true })
        })
        axios.get.mockClear()

        await c.link('attach', 'purchaseOrder', 3)

        expect(axios.get).toHaveBeenCalledWith('/api/search/audit', expect.objectContaining({ params: { check: 'indirect' } }))
        expect(c.auditStale).toBe(false)
    })

    test('opening loads the first check lazily and closing aborts nothing further', async () => {
        const c = makeComponent()
        expect(axios.get).not.toHaveBeenCalled()
        axios.get.mockResolvedValueOnce(okResponse({ check: 'indirect', rows, truncated: true }))

        await c.toggleAudit()

        expect(axios.get).toHaveBeenCalledWith('/api/search/audit', expect.objectContaining({ params: { check: 'indirect' } }))
        expect(c.auditRows).toEqual(rows)
        expect(c.auditTruncated).toBe(true)
        expect(c.auditDone).toBe(true)
        expect(c.auditLoading).toBe(false)

        c.toggleAudit()
        expect(c.auditOpen).toBe(false)
    })

    test('switching checks refetches and ignores unknown checks', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows: [], truncated: false }))
        await c.toggleAudit()

        await c.setAuditCheck('orphan')
        c.setAuditCheck('bogus')

        expect(c.auditCheck).toBe('orphan')
        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(c.auditDone).toBe(true)
        expect(c.auditRows).toEqual([])
    })

    test('a stale audit response never overwrites the newer check', async () => {
        const c = makeComponent()
        c.auditOpen = true
        let resolveFirst
        axios.get.mockImplementationOnce(() => new Promise(res => { resolveFirst = res }))
        const first = c.loadAudit('indirect')
        axios.get.mockResolvedValueOnce(okResponse({ rows, truncated: false }))

        await c.loadAudit('mismatch')
        resolveFirst(okResponse({ rows: [{ type: 'registeredOrder', id: 9, identifier: 'X', detail: [] }], truncated: true }))
        await first

        expect(c.auditRows).toEqual(rows)
        expect(c.auditTruncated).toBe(false)
    })

    test('a failure raises the error flag', async () => {
        const c = makeComponent()
        axios.get.mockRejectedValueOnce(new Error('boom'))

        await c.toggleAudit()

        expect(c.auditError).toBe(true)
        expect(c.auditLoading).toBe(false)
    })

    test('keeps the truncated and unavailable flags from the response', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValueOnce(okResponse({ rows: [], truncated: true, unavailable: false }))
        await c.toggleAudit()
        expect(c.auditDone && c.auditTruncated && !c.auditUnavailable && c.auditRows.length === 0).toBe(true)

        axios.get.mockResolvedValueOnce(okResponse({ rows: [], truncated: false, unavailable: true }))
        await c.loadAudit('orphan')
        expect(c.auditUnavailable).toBe(true)
    })

    test('a successful link marks the audit stale and returning to it reloads the check', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows, truncated: false }))
        await c.toggleAudit()
        c.canLink = true
        c.linkRoId = 4
        c.selectedResult = { type: 'registeredOrder', id: 4 }
        axios.post = vi.fn().mockResolvedValue(okResponse({ ok: true }))
        c.refreshChain = vi.fn()
        c.refreshHistory = vi.fn()

        await c.link('attach', 'purchaseOrder', 3)

        expect(c.auditStale).toBe(true)
        expect(c.auditRows).toEqual([])

        axios.get.mockClear()
        c.clearSelected()

        expect(axios.get).toHaveBeenCalledWith('/api/search/audit', expect.objectContaining({ params: { check: 'indirect' } }))
        expect(c.auditStale).toBe(false)
    })

    test('clicking a row opens the normal chain view through selectResult', async () => {
        const c = makeComponent()
        c.selectResult = vi.fn()

        await c.openAuditRow({ ...rows[0], name: 'RO-4 ┆ A => B', label: 'Registered Order', icon: 'document-check', color: 'green', theme: 'bg-green-50', url: '/edit/4' })

        expect(c.selectResult).toHaveBeenCalledWith({
            type: 'registeredOrder', id: 4, title: 'RO-4 ┆ A => B', subtitle: 'Registered Order',
            icon: 'document-check', color: 'green', theme: 'bg-green-50', url: '/edit/4'
        })
    })

    test('arrow navigation walks audit cards through the shared data-card list', () => {
        const c = makeComponent()
        const cards = [{ focus: vi.fn() }, { focus: vi.fn() }]
        c.$root = { querySelectorAll: () => cards }
        c.$el = cards[0]

        c.moveFocus(1)
        c.$el = cards[1]
        c.moveFocus(1)

        expect(cards[1].focus).toHaveBeenCalledTimes(1)
        expect(cards[0].focus).toHaveBeenCalledTimes(1)
    })
})

describe('search.performSearch', () => {
    test('clears everything for queries shorter than two characters without calling the API', async () => {
        const c = makeComponent()
        c.searchQuery = 'a'
        c.results = [{ title: 'stale' }]

        await c.performSearch()

        expect(c.results).toEqual([])
        expect(c.selectedResult).toBeNull()
        expect(c.byUser).toBeNull()
        expect(c.isSearching).toBe(false)
        expect(axios.get).not.toHaveBeenCalled()
    })

    test('stores the spotlight results and the by_user payload', async () => {
        axios.get.mockResolvedValue(okResponse({ results: [{ title: 'PR-1' }], by_user: 'alice' }))

        const c = makeComponent()
        c.searchQuery = 'PR'
        await c.performSearch()

        expect(axios.get).toHaveBeenCalledWith('/api/search/spotlight', {
            params: { q: 'PR' },
            signal: expect.any(AbortSignal),
        })
        expect(c.results).toEqual([{ title: 'PR-1' }])
        expect(c.byUser).toBe('alice')
        expect(c.isSearching).toBe(false)
    })

    test('a superseded search never clobbers the newer call state', async () => {
        axios.get.mockImplementationOnce((_url, { signal }) => new Promise((_resolve, reject) => {
            signal.addEventListener('abort', () => setTimeout(() => reject(new Error('canceled')), 0))
        }))
        axios.get.mockResolvedValueOnce(okResponse({ results: [{ title: 'second' }] }))

        const c = makeComponent()
        c.searchQuery = 'PR'
        const first = c.performSearch()
        const second = c.performSearch()

        await Promise.allSettled([first, second])

        expect(c.results).toEqual([{ title: 'second' }])
        expect(c.isSearching).toBe(false)
    })

    test('a real failure empties the results without throwing', async () => {
        axios.get.mockRejectedValue(new Error('boom'))

        const c = makeComponent()
        c.searchQuery = 'PR'
        await c.performSearch()

        expect(c.results).toEqual([])
        expect(c.isSearching).toBe(false)
    })
})

describe('search.performSearch after a selection', () => {
    test('clears the chain, reference, history state and loading flag', async () => {
        axios.get.mockResolvedValue(okResponse({ results: [] }))

        const c = makeComponent()
        c.searchQuery = 'PR'
        c.selectedResult = { type: 'a', id: 1 }
        c.chain = [{ key: 'x' }]
        c.reference = { contract: 'C' }
        c.chainLoading = true
        c.historyOpen = { 'x:1': true }
        c.historyRows = { 'x:1': [] }

        await c.performSearch()

        expect(c.selectedResult).toBeNull()
        expect(c.chain).toEqual([])
        expect(c.reference).toBeNull()
        expect(c.chainLoading).toBe(false)
        expect(c.historyOpen).toEqual({})
        expect(c.historyRows).toEqual({})
    })
})

describe('search.selectResult', () => {
    test('selects the result but skips the chain call without type/id', async () => {
        const c = makeComponent()
        c.breadcrumb = { custom: { state: 'upcoming', label: 'Custom' } }

        await c.selectResult({ title: 'bare' })

        expect(c.selectedResult).toEqual({ title: 'bare' })
        expect(c.chain).toEqual([])
        expect(axios.get).not.toHaveBeenCalled()
    })

    test('loads the chain and replaces the breadcrumb wholesale', async () => {
        const breadcrumb = { payment: { state: 'done', label: 'Payment' } }
        axios.get.mockResolvedValue(okResponse({ chain: [{ title: 'RO-1' }], breadcrumb }))

        const c = makeComponent()
        await c.selectResult({ type: 'registered_order', id: 7 })

        expect(axios.get).toHaveBeenCalledWith('/api/search/chain', {
            params: { type: 'registered_order', id: 7 },
            signal: expect.any(AbortSignal),
        })
        expect(c.chain).toEqual([{ title: 'RO-1' }])
        expect(c.breadcrumb).toEqual(breadcrumb)
        expect(c.chainLoading).toBe(false)

        const stages = c.breadcrumbStages()
        expect(stages).toHaveLength(1)
        expect(stages[0]).toMatchObject({ key: 'payment', state: 'done', isLast: true })
    })

    test('a chain failure raises the error flag without throwing', async () => {
        axios.get.mockRejectedValue(new Error('boom'))

        const c = makeComponent()
        await c.selectResult({ type: 'shipment', id: 3 })

        expect(c.chain).toEqual([])
        expect(c.chainError).toBe(true)
        expect(c.chainLoading).toBe(false)
    })

    test('a superseded chain load never clobbers the newer call state', async () => {
        axios.get.mockImplementationOnce((_url, { signal }) => new Promise((_resolve, reject) => {
            signal.addEventListener('abort', () => setTimeout(() => reject(new Error('canceled')), 0))
        }))
        axios.get.mockResolvedValueOnce(okResponse({ anchor: { type: 'b', id: 2 }, chain: [{ title: 'second' }] }))

        const c = makeComponent()
        const first = c.selectResult({ type: 'a', id: 1 })
        const second = c.selectResult({ type: 'b', id: 2 })

        await Promise.allSettled([first, second])

        expect(c.chain).toEqual([{ title: 'second' }])
        expect(c.chainError).toBe(false)
        expect(c.chainLoading).toBe(false)
    })
})

describe('search.groups', () => {
    const hit = (group, id) => ({ type: 't', id, group })

    test('orders best, deal, unregistered, other and drops empty groups', () => {
        const c = makeComponent()
        c.results = [hit('other', 1), hit('deal', 2), hit('best', 3)]

        expect(c.groups().map(g => g.key)).toEqual(['best', 'deal', 'other'])
    })

    test('caps deals at 12 and flags more', () => {
        const c = makeComponent()
        c.results = Array.from({ length: 13 }, (_, i) => hit('deal', i))

        const [deals] = c.groups()

        expect(deals.items).toHaveLength(12)
        expect(deals.more).toBe(true)
    })

    test('flags more from the truncated response even at 12 or fewer deals', () => {
        const c = makeComponent()
        c.results = [hit('deal', 1)]

        expect(c.groups()[0].more).toBe(false)

        c.truncated = true
        expect(c.groups()[0].more).toBe(true)
    })
})

describe('search stale responses', () => {
    test('a response for an old query is discarded', async () => {
        let resolve
        axios.get.mockImplementationOnce(() => new Promise(r => { resolve = r }))

        const c = makeComponent()
        c.searchQuery = 'RO-12'
        const pending = c.performSearch()
        c.searchQuery = 'PI-99'
        resolve(okResponse({ results: [{ title: 'RO-12' }] }))
        await pending

        expect(c.results).toEqual([])
    })

    test('a response for the current query is kept', async () => {
        axios.get.mockResolvedValue(okResponse({ results: [{ title: 'PI-99' }], groups_truncated: ['other'] }))

        const c = makeComponent()
        c.searchQuery = ' PI-99 '
        await c.performSearch()

        expect(c.results).toEqual([{ title: 'PI-99' }])
        expect(c.groupsTruncated).toEqual(['other'])
    })

    test('typing aborts the in-flight request and clears results at once', () => {
        const c = makeComponent()
        c._searchCtrl = new AbortController()
        const ctrl = c._searchCtrl
        c.results = [{ title: 'old' }]
        c.searchQuery = 'PI'

        c.invalidateSearch()

        expect(ctrl.signal.aborted).toBe(true)
        expect(c.results).toEqual([])
        expect(c.isSearching).toBe(true)
    })
})

describe('search.groups truncation notice', () => {
    test('any group listed in groups_truncated shows the notice', () => {
        const c = makeComponent()
        c.results = [{ type: 't', id: 1, group: 'other' }, { type: 't', id: 2, group: 'best' }]
        c.groupsTruncated = ['other']

        expect(Object.fromEntries(c.groups().map(g => [g.key, g.more]))).toEqual({ best: false, other: true })
    })
})

describe('search.marks', () => {
    test('splits the text around case-insensitive matches', () => {
        const c = makeComponent()
        c.searchQuery = 'ct-7731'

        expect(c.marks('PI CT-7731 x')).toEqual([
            { t: 'PI ', m: false }, { t: 'CT-7731', m: true }, { t: ' x', m: false },
        ])
    })

    test('returns the whole text unmarked for an empty query or no match', () => {
        const c = makeComponent()

        expect(c.marks('abc')).toEqual([{ t: 'abc', m: false }])

        c.searchQuery = 'zzz'
        expect(c.marks('abc')).toEqual([{ t: 'abc', m: false }])
    })

    test('treats every character except - _ / and whitespace literally', () => {
        const c = makeComponent()
        c.searchQuery = 'a.c'

        expect(c.marks('abc')).toEqual([{ t: 'abc', m: false }])

        c.searchQuery = 'PO%12'
        expect(c.marks('PO-12')).toEqual([{ t: 'PO-12', m: false }])

        c.searchQuery = 'po 12'
        expect(c.marks('PO-12')).toEqual([{ t: 'PO-12', m: true }])

        c.searchQuery = '.*'
        expect(c.marks('x.*y')).toEqual([
            { t: 'x', m: false }, { t: '.*', m: true }, { t: 'y', m: false },
        ])
    })

    test('folds Persian digits and ignores separators and case, mapping back to the original text', () => {
        const c = makeComponent()

        c.searchQuery = 'RO-۱۲'
        expect(c.marks('RO-12')).toEqual([{ t: 'RO-12', m: true }])

        c.searchQuery = 'ro 12'
        expect(c.marks('x RO-12 y')).toEqual([
            { t: 'x ', m: false }, { t: 'RO-12', m: true }, { t: ' y', m: false },
        ])

        c.searchQuery = '12'
        expect(c.marks('RO-۱۲')).toEqual([{ t: 'RO-', m: false }, { t: '۱۲', m: true }])
    })
})

describe('search.summary', () => {
    const stage = (attached, records) => ({ attached, count: records.length, records })

    test('counts stages, records, indirect links and mismatch kinds', () => {
        const c = makeComponent()
        c.chain = [
            stage(true, [{ tag: 'direct', mismatch: { contract: 'A' } }, { tag: 'indirect', mismatch: { contract: 'B', seller: 'S' } }]),
            stage(true, [{ tag: null, mismatch: {} }]),
            stage(false, []),
        ]

        expect(c.summary()).toEqual({
            stages: 2,
            total: 3,
            records: 3,
            indirect: 1,
            mismatches: [{ kind: 'contract', n: 2 }, { kind: 'seller', n: 1 }],
            consistent: false,
        })
    })

    test('reports all links consistent when nothing is indirect or mismatched', () => {
        const c = makeComponent()
        c.chain = [stage(true, [{ tag: 'direct', mismatch: {} }])]

        expect(c.summary()).toMatchObject({ indirect: 0, mismatches: [], consistent: true })
    })
})

describe('search.choice', () => {
    test('picks the singular or plural form and fills the count', () => {
        const c = makeComponent()

        expect(c.choice(':n record|:n records', 1)).toBe('1 record')
        expect(c.choice(':n record|:n records', 3)).toBe('3 records')
        expect(c.choice(':n indirect', 2)).toBe('2 indirect')
    })
})

describe('search.toggleHistory', () => {
    test('fetches once per record and keeps the rows cached across toggles', async () => {
        axios.get.mockResolvedValue(okResponse({ rows: [{ at: 'd', who: 'w', text: 't' }] }))

        const c = makeComponent()
        const rec = { id: 5 }

        await c.toggleHistory(rec, 'payment')
        await c.toggleHistory(rec, 'payment')
        await c.toggleHistory(rec, 'payment')

        expect(axios.get).toHaveBeenCalledTimes(1)
        expect(axios.get).toHaveBeenCalledWith('/api/search/history', {
            params: { type: 'payment', id: 5 },
            signal: expect.any(AbortSignal),
        })
        expect(c.historyRows['payment:5']).toEqual([{ at: 'd', who: 'w', text: 't' }])
        expect(c.historyOpen['payment:5']).toBe(true)
    })

    test('a failed load is marked false and retried on the next open', async () => {
        axios.get.mockRejectedValueOnce(new Error('boom'))
        axios.get.mockResolvedValueOnce(okResponse({ rows: [] }))

        const c = makeComponent()
        const rec = { id: 1 }

        await c.toggleHistory(rec, 'shipment')
        expect(c.historyRows['shipment:1']).toBe(false)

        await c.toggleHistory(rec, 'shipment')
        await c.toggleHistory(rec, 'shipment')

        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(c.historyRows['shipment:1']).toEqual([])
    })
})

describe('search.clearSearch', () => {
    test('aborts in-flight requests, empties the box and refocuses it', () => {
        const c = makeComponent()
        const focus = vi.fn()
        c.$refs = { searchInput: { focus } }
        c._searchCtrl = new AbortController()
        c._chainCtrl = new AbortController()
        const search = c._searchCtrl
        const chain = c._chainCtrl
        c.searchQuery = 'PO'
        c.results = [{ title: 'x' }]
        c.selectedResult = { title: 'x' }

        c.clearSearch()

        expect(search.signal.aborted).toBe(true)
        expect(chain.signal.aborted).toBe(true)
        expect(c.searchQuery).toBe('')
        expect(c.results).toEqual([])
        expect(c.selectedResult).toBeNull()
        expect(focus).toHaveBeenCalled()
    })
})

describe('search focus management', () => {
    test('opening focuses the chain box and closing restores the originating card', async () => {
        axios.get.mockResolvedValue(okResponse({ chain: [] }))

        const c = makeComponent()
        const card = { dataset: { key: 't:1' }, focus: vi.fn() }
        const chainBox = { focus: vi.fn() }
        const searchInput = { focus: vi.fn() }
        c.$nextTick = (fn) => fn()
        c.$refs = { chainBox, searchInput }
        c.$root = { querySelectorAll: () => [card] }

        await c.selectResult({ type: 't', id: 1 })
        expect(chainBox.focus).toHaveBeenCalled()

        c.closeSelected()
        expect(card.focus).toHaveBeenCalled()
        expect(searchInput.focus).not.toHaveBeenCalled()
    })

    test('closing falls back to the search input when the card is gone', async () => {
        axios.get.mockResolvedValue(okResponse({ chain: [] }))

        const c = makeComponent()
        const searchInput = { focus: vi.fn() }
        c.$nextTick = (fn) => fn()
        c.$refs = { searchInput }
        c.$root = { querySelectorAll: () => [] }

        await c.selectResult({ type: 't', id: 1 })
        c.closeSelected()

        expect(searchInput.focus).toHaveBeenCalled()
    })
})

describe('search.moveFocus', () => {
    test('moves focus to the neighbouring card and wraps around', () => {
        const c = makeComponent()
        const cards = [1, 2, 3].map(() => ({ focus: vi.fn() }))
        c.$root = { querySelectorAll: () => cards }

        c.$el = cards[2]
        c.moveFocus(1)
        expect(cards[0].focus).toHaveBeenCalled()

        c.$el = cards[0]
        c.moveFocus(-1)
        expect(cards[2].focus).toHaveBeenCalled()
    })
})

describe('search.anchorDetails', () => {
    test('stores the anchor details, clears them on the next selection, and leaves none on failure', async () => {
        const details = [{ label: 'Total', value: '1' }]
        axios.get.mockResolvedValueOnce(okResponse({ chain: [], anchor: { details } }))

        const c = makeComponent()
        await c.selectResult({ type: 'a', id: 1 })
        expect(c.anchorDetails).toEqual(details)

        axios.get.mockRejectedValueOnce(new Error('boom'))
        const next = c.selectResult({ type: 'b', id: 2 })
        expect(c.anchorDetails).toEqual([])
        await next

        expect(c.anchorDetails).toEqual([])
        expect(c.chainError).toBe(true)
    })
})

describe('search.reference.others', () => {
    test('stores the other ROs, clears them on the next selection, and re-anchors via the chain endpoint', async () => {
        const others = [{ type: 'registeredOrder', id: 9, identifier: 'RO-9', url: '/ro/9/edit' }]
        axios.get.mockResolvedValueOnce(okResponse({ chain: [], reference: { others } }))

        const c = makeComponent()
        await c.selectResult({ type: 'purchaseOrder', id: 1 })
        expect(c.reference.others).toEqual(others)

        axios.get.mockResolvedValueOnce(okResponse({ chain: [], reference: null }))
        const o = others[0]
        const next = c.selectResult({ type: o.type, id: o.id, title: o.identifier, url: o.url })
        expect(c.reference).toBeNull()
        await next

        expect(c.selectedResult.url).toBe('/ro/9/edit')
        expect(axios.get).toHaveBeenLastCalledWith('/api/search/chain', {
            params: { type: 'registeredOrder', id: 9 },
            signal: expect.any(AbortSignal),
        })
    })
})

describe('search.registerUrl', () => {
    test('stores the chain register_url, and clears it on the next selection and on close', async () => {
        axios.get.mockResolvedValueOnce(okResponse({ chain: [], register_url: '/r/create' }))

        const c = makeComponent()
        await c.selectResult({ type: 'a', id: 1 })
        expect(c.registerUrl).toBe('/r/create')

        axios.get.mockResolvedValueOnce(okResponse({ chain: [], register_url: null }))
        const next = c.selectResult({ type: 'b', id: 2 })
        expect(c.registerUrl).toBeNull()
        await next
        expect(c.registerUrl).toBeNull()

        c.registerUrl = '/x'
        c.clearSelected()
        expect(c.registerUrl).toBeNull()
    })
})

describe('search.clearSelected', () => {
    test('resets the selection and chain', async () => {
        const c = makeComponent()
        c.selectedResult = { title: 'PR-1' }
        c.chain = [{ title: 'RO-1' }]
        c.chainError = true

        c.clearSelected()

        expect(c.selectedResult).toBeNull()
        expect(c.chain).toEqual([])
        expect(c.chainError).toBe(false)
    })
})
describe('search attach/detach', () => {
    const chainData = (over = {}) => ({
        can_link: true,
        link_types: ['purchaseRequest', 'proformaInvoice', 'purchaseOrder'],
        reference: { type: 'registeredOrder', id: 7 },
        chain: [{ key: 'purchaseOrder', records: [{ id: 1, tag: 'direct' }, { id: 2, tag: 'indirect' }] }],
        ...over,
    })

    const linked = async (data = chainData(), open = true) => {
        const c = makeComponent()
        axios.get.mockResolvedValueOnce(okResponse(data))
        await c.selectResult({ type: 'registeredOrder', id: 7 })
        if (open) c.toggleLink()
        return c
    }

    test('picker keeps only the chosen type and skips directly linked records', async () => {
        const c = await linked()
        c.linkType = 'purchaseOrder'
        c.linkResults = [
            { type: 'purchaseOrder', id: 1 }, { type: 'purchaseOrder', id: 2 },
            { type: 'purchaseOrder', id: 3 }, { type: 'proformaInvoice', id: 4 },
        ]

        expect(c.linkCandidates().map(r => r.id)).toEqual([2, 3])
    })

    test('picker flattens deal cards matched records and dedupes by id', async () => {
        const c = await linked()
        c.linkType = 'purchaseOrder'
        c.linkResults = [
            { type: 'registeredOrder', id: 7, matched: [{ type: 'purchaseOrder', id: 1 }, { type: 'purchaseOrder', id: 5 }, { type: 'proformaInvoice', id: 6 }] },
            { type: 'purchaseOrder', id: 5, matched: [] },
            { type: 'purchaseOrder', id: 8 },
        ]

        expect(c.linkCandidates().map(r => r.id)).toEqual([5, 8])
    })

    test('link_statuses hides ineligible results and chips with an unknown status, spares no-rule types', async () => {
        const c = await linked(chainData({ link_statuses: { purchaseOrder: ['Authorized'], proformaInvoice: [] } }))
        c.linkType = 'purchaseOrder'
        c.linkResults = [
            { type: 'purchaseOrder', id: 11, status_en: 'Authorized' },
            { type: 'purchaseOrder', id: 12, status_en: 'Draft' },
            { type: 'registeredOrder', id: 7, matched: [{ type: 'purchaseOrder', id: 13, status_en: 'Authorized' }, { type: 'purchaseOrder', id: 14, status_en: 'Draft' }, { type: 'purchaseOrder', id: 15 }] },
        ]
        expect(c.linkCandidates().map(r => r.id)).toEqual([11, 13])

        c.linkType = 'proformaInvoice'
        c.linkResults = [{ type: 'proformaInvoice', id: 4, status_en: 'Draft' }]
        expect(c.linkCandidates().map(r => r.id)).toEqual([4])
    })

    test('link_types limits the picker select, Attach and Detach', async () => {
        const c = await linked(chainData({ link_types: ['purchaseOrder'] }))
        const entry = c.chain[0]

        expect(c.linkTypes).toEqual(['purchaseOrder'])
        expect(c.linkType).toBe('purchaseOrder')
        expect(c.canDetach(entry, entry.records[0])).toBe(true)
        expect(c.canDetach({ key: 'proformaInvoice' }, { tag: 'direct' })).toBe(false)

        const none = await linked(chainData({ link_types: [] }), false)
        expect(none.canLink).toBe(false)
    })

    test('the target RO is pinned and a chain refresh onto another RO closes the picker', async () => {
        const c = await linked()
        expect(c.linkRoId).toBe(7)
        c.linkQuery = 'abc'
        axios.get.mockResolvedValueOnce(okResponse(chainData({ reference: { type: 'registeredOrder', id: 9 } })))

        await c.refreshChain()

        expect(c.linkOpen).toBe(false)
        expect(c.linkRoId).toBeNull()
        expect(c.linkQuery).toBe('')
        axios.post = vi.fn()
        await c.link('attach', 'purchaseOrder', 3)
        expect(axios.post).not.toHaveBeenCalled()
    })

    test('a successful write drops the pinned RO history and reloads it when it was open', async () => {
        const c = await linked()
        c.historyOpen['registeredOrder:7'] = true
        c.historyRows['registeredOrder:7'] = [{ text: 'old' }]
        axios.post = vi.fn().mockResolvedValue(okResponse({ ok: true }))
        axios.get
            .mockResolvedValueOnce(okResponse(chainData()))
            .mockResolvedValueOnce(okResponse({ rows: [{ text: 'new' }] }))

        await c.link('attach', 'purchaseOrder', 3)

        expect(axios.get).toHaveBeenLastCalledWith('/api/search/history', expect.objectContaining({ params: { type: 'registeredOrder', id: 7 } }))
        expect(c.historyOpen['registeredOrder:7']).toBe(true)
        expect(c.historyRows['registeredOrder:7']).toEqual([{ text: 'new' }])
        expect(c.linkRoId).toBeNull()
    })

    test('attach posts the body then refetches the chain and closes the picker', async () => {
        const c = await linked()
        axios.post = vi.fn().mockResolvedValue(okResponse({ ok: true, changed: true }))
        axios.get.mockResolvedValueOnce(okResponse(chainData()))
        const seen = []
        c.$nextTick = vi.fn(() => { seen.push(c.chain.length) })

        await c.link('attach', 'purchaseOrder', 3)

        expect(seen[0]).toBe(0)
        expect(c.chain).toHaveLength(1)
        expect(axios.post).toHaveBeenCalledWith('/api/search/link', { action: 'attach', ro_id: 7, type: 'purchaseOrder', id: 3 })
        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(c.linkOpen).toBe(false)
        expect(c.linkMessage).toEqual({ ok: true, kind: 'attach' })
        expect(c.linkBusy).toBe(false)
    })

    test('detach needs two clicks and only applies to direct linkable records', async () => {
        const c = await linked(chainData(), false)
        axios.post = vi.fn().mockResolvedValue(okResponse({ ok: true }))
        axios.get.mockResolvedValueOnce(okResponse(chainData()))
        const entry = c.chain[0]

        expect(c.canDetach(entry, entry.records[0])).toBe(true)
        expect(c.canDetach(entry, entry.records[1])).toBe(false)

        await c.detach('purchaseOrder', entry.records[0])
        expect(axios.post).not.toHaveBeenCalled()
        expect(c.pendingDetach).toBe('purchaseOrder:1')

        await c.detach('purchaseOrder', entry.records[0])
        expect(axios.post).toHaveBeenCalledWith('/api/search/link', { action: 'detach', ro_id: 7, type: 'purchaseOrder', id: 1 })
        expect(c.pendingDetach).toBeNull()
    })

    test('a blocked attach explains which status the record needs', async () => {
        const c = await linked(chainData({
            link_statuses: { purchaseOrder: ['Approved'] },
            link_status_labels: { Approved: 'Approved-fa' },
            chain: [{ key: 'purchaseOrder', records: [
                { id: 1, tag: 'direct', statuses: [{ en: 'Approved', live: true }] },
                { id: 2, tag: 'indirect', statuses: [{ en: 'Approved', live: true }] },
                { id: 3, tag: 'indirect', statuses: [{ en: 'Submitted', live: true }] },
                { id: 4, tag: 'indirect', statuses: [{ en: 'Approved', live: false }] },
            ] }],
        }))
        const [direct, ok, blocked, trashed] = c.chain[0].records

        expect(c.attachNeeds(c.chain[0], direct)).toBe('')
        expect(c.attachNeeds(c.chain[0], ok)).toBe('')
        expect(c.attachNeeds(c.chain[0], blocked)).toBe('Approved-fa')
        expect(c.attachNeeds(c.chain[0], trashed)).toBe('')
    })

    test('attach shows only on indirect linkable records whose status is allowed', async () => {
        const c = await linked(chainData({
            link_statuses: { purchaseOrder: ['Approved'] },
            chain: [{ key: 'purchaseOrder', records: [
                { id: 1, tag: 'direct', statuses: [{ en: 'Approved', live: true }] },
                { id: 2, tag: 'indirect', statuses: [{ en: 'Approved', live: true }] },
                { id: 3, tag: 'indirect', statuses: [{ en: 'Draft', live: true }] },
                { id: 4, tag: 'indirect' },
                { id: 5, tag: 'indirect', statuses: [{ en: 'Approved', live: false }] },
            ] }],
        }))
        const [direct, ok, wrongStatus, noStatus, deletedStatus] = c.chain[0].records

        expect(c.canAttach(c.chain[0], direct)).toBe(false)
        expect(c.canAttach(c.chain[0], ok)).toBe(true)
        expect(c.canAttach(c.chain[0], wrongStatus)).toBe(false)
        expect(c.canAttach(c.chain[0], noStatus)).toBe(false)
        expect(c.canAttach(c.chain[0], deletedStatus)).toBe(false)
        expect(c.canAttach({ key: 'shipment' }, ok)).toBe(false)
    })

    test('attach on an indirect card needs two clicks, posts against the reference RO and never opens the picker', async () => {
        const c = await linked(chainData(), false)
        axios.post = vi.fn().mockResolvedValue(okResponse({ ok: true, changed: true }))
        axios.get.mockResolvedValueOnce(okResponse(chainData()))
        const rec = { id: 2, tag: 'indirect' }

        await c.attach('purchaseOrder', rec)
        expect(c.pendingAttach).toBe('purchaseOrder:2')
        expect(axios.post).not.toHaveBeenCalled()

        await c.attach('purchaseOrder', rec)
        expect(axios.post).toHaveBeenCalledWith('/api/search/link', { action: 'attach', ro_id: 7, type: 'purchaseOrder', id: 2 })
        expect(c.pendingAttach).toBeNull()
        expect(c.linkMessage).toEqual({ ok: true, kind: 'attach' })
        expect(c.linkOpen).toBe(false)
    })

    test('arming one confirm disarms the other and a timeout disarms it', async () => {
        vi.useFakeTimers()
        const c = await linked(chainData(), false)

        c.attach('purchaseOrder', { id: 2 })
        c.detach('purchaseOrder', { id: 1 })
        expect(c.pendingAttach).toBeNull()
        expect(c.pendingDetach).toBe('purchaseOrder:1')

        vi.advanceTimersByTime(5000)
        expect(c.pendingDetach).toBeNull()
        vi.useRealTimers()
    })

    test('can_link false hides everything and blocks posting', async () => {
        const c = await linked(chainData({ can_link: false }))
        axios.post = vi.fn()

        expect(c.canLink).toBe(false)
        expect(c.canDetach(c.chain[0], c.chain[0].records[0])).toBe(false)
        await c.link('attach', 'purchaseOrder', 3)
        expect(axios.post).not.toHaveBeenCalled()
    })

    test('errors surface the server message and keep the chain', async () => {
        const c = await linked()
        axios.post = vi.fn().mockRejectedValue({ response: { data: { message: 'Not allowed' } } })

        await c.link('attach', 'purchaseOrder', 3)

        expect(c.linkMessage).toEqual({ ok: false, text: 'Not allowed' })
        expect(c.chain).toHaveLength(1)
        expect(c.linkBusy).toBe(false)
    })

    test('a stale picker response is ignored', async () => {
        const c = await linked()
        c.linkOpen = true
        let resolveFirst
        axios.get.mockImplementationOnce(() => new Promise(res => { resolveFirst = res }))
        c.linkQuery = 'abc'
        const first = c.searchLink()

        c.linkQuery = 'abcd'
        axios.get.mockResolvedValueOnce(okResponse({ results: [{ type: 'purchaseOrder', id: 9 }] }))
        await c.searchLink()
        resolveFirst(okResponse({ results: [{ type: 'purchaseOrder', id: 5 }] }))
        await first

        expect(c.linkResults.map(r => r.id)).toEqual([9])
        expect(axios.get).toHaveBeenLastCalledWith('/api/search/spotlight', expect.objectContaining({ params: { q: 'abcd', type: c.linkType } }))
    })

    test('selecting another result clears the picker state', async () => {
        const c = await linked()
        c.linkOpen = true
        c.linkQuery = 'x'
        c.pendingDetach = 'purchaseOrder:1'
        axios.get.mockResolvedValueOnce(okResponse(chainData({ can_link: false })))

        await c.selectResult({ type: 'registeredOrder', id: 8 })

        expect(c.linkOpen).toBe(false)
        expect(c.linkQuery).toBe('')
        expect(c.pendingDetach).toBeNull()
    })

    test('a multi-click never confirms and never arms', async () => {
        const c = await linked(chainData(), false)
        axios.post = vi.fn()
        const rec = { id: 2, tag: 'indirect' }

        c.attach('purchaseOrder', rec, { detail: 1 })
        expect(c.pendingAttach).toBe('purchaseOrder:2')
        await c.attach('purchaseOrder', rec, { detail: 2 })
        expect(axios.post).not.toHaveBeenCalled()
        expect(c.pendingAttach).toBe('purchaseOrder:2')

        c.cancelDetach()
        c.detach('purchaseOrder', { id: 1 }, { detail: 2 })
        expect(c.pendingDetach).toBeNull()
    })
})

describe('search audit view switching and last visited', () => {
    const rows = [{ type: 'registeredOrder', id: 4, records: [{ type: 'purchaseOrder', id: 1 }] }]

    test('the switch closes an open chain and flips the mode both ways', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows }))
        c.selectedResult = { type: 'purchaseOrder', id: 1 }

        await c.openAudit()
        expect(c.selectedResult).toBeNull()
        expect(c.auditOpen).toBe(true)

        c.selectedResult = { type: 'registeredOrder', id: 4 }
        c.showSearch()
        expect(c.selectedResult).toBeNull()
        expect(c.auditOpen).toBe(false)
        expect(c.auditRows).toEqual([])
    })

    test('typing or searching from the audit closes the chain without reloading the audit', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows, results: [] }))
        await c.openAudit()
        c.selectedResult = { type: 'registeredOrder', id: 4 }
        c.auditStale = true
        axios.get.mockClear()
        c.searchQuery = 'abc'

        c.invalidateSearch()
        expect(c.auditOpen).toBe(false)
        expect(c.selectedResult).toBeNull()

        await c.performSearch()
        expect(axios.get).not.toHaveBeenCalledWith('/api/search/audit', expect.anything())
    })

    test('opening an audit record fills the search box and asks the page to switch to the Search tab', async () => {
        const c = makeComponent()
        c.$dispatch = vi.fn()

        c.openAuditRow({ type: 'registeredOrder', id: 4, identifier: 'RO-4', name: 'RO-4 ┆ A => B' })

        expect(c.searchQuery).toBe('RO-4')
        expect(c.selectedResult.id).toBe(4)
        expect(c.$dispatch).toHaveBeenCalledWith('lp-tab', 'search')
    })

    test('a queued search never replaces the open Audit panel, and an audit record drops the old results', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows }))
        c.results = [{ id: 1 }]
        await c.openAudit()
        axios.get.mockClear()

        c.searchQuery = 'bolt'
        await c.performSearch()
        expect(c.auditOpen).toBe(true)
        expect(c.isSearching).toBe(false)
        expect(axios.get).not.toHaveBeenCalled()

        c.$dispatch = vi.fn()
        c.openAuditRow(rows[0])
        expect(c.results).toEqual([])
    })

    test('returning to Search after an Audit round trip re-runs the search instead of showing a false empty list', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows }))
        await c.openAudit()
        axios.get.mockClear()
        axios.get.mockResolvedValue(okResponse({ results: [{ id: 4, type: 'registeredOrder', group: 'best' }] }))
        c.searchQuery = 'RO-4'

        c.leaveAudit()
        await Promise.resolve()

        expect(c.auditOpen).toBe(false)
        expect(axios.get).toHaveBeenCalledWith('/api/search/spotlight', expect.anything())
    })

    test('a search queued before opening an audit finding is dropped, typed input still runs', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ results: [] }))
        c.searchQuery = 'bolt'
        c.invalidateSearch()
        c.$dispatch = vi.fn()
        c.openAuditRow({ type: 'registeredOrder', id: 4, identifier: 'RO-4' })
        axios.get.mockClear()

        await c.runTyped()
        expect(axios.get).not.toHaveBeenCalledWith('/api/search/spotlight', expect.anything())
        expect(c.selectedResult.id).toBe(4)

        c.searchQuery = 'RO-4'
        c.invalidateSearch()
        await c.runTyped()
        expect(axios.get).toHaveBeenCalledWith('/api/search/spotlight', expect.anything())
    })

    test('a missing record is an error state without edit link, a pipeline-less record is not, a failed refresh disables Link, a truncated stage is never "consistent"', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ anchor: null, chain: [] }))
        await c.selectResult({ type: 'registeredOrder', id: 9 })
        expect(c.chainError).toBe(true)
        expect(c.chainMissing).toBe(true)

        axios.get.mockResolvedValue(okResponse({ anchor: { type: 'product', id: 3, details: [] }, chain: [], reference: null }))
        await c.selectResult({ type: 'product', id: 3 })
        expect(c.chainError).toBe(false)
        expect(c.chainMissing).toBe(false)

        c.canLink = true
        axios.get.mockRejectedValue(new Error('x'))
        await c.refreshChain()
        expect(c.canLink).toBe(false)

        c.chain = [{ key: 'purchaseOrder', records: [{ tag: 'direct' }], count: 1, truncated: true }]
        expect(c.summary().consistent).toBe(false)
        c.chain = [{ key: 'purchaseOrder', records: [{ tag: 'direct' }], count: 1, truncated: false }]
        expect(c.summary().consistent).toBe(true)
    })

    test('a Link that finishes after a newer search keeps those results; Back re-runs the search once', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ results: [{ id: 1, group: 'best', type: 'purchaseOrder' }] }))
        c.searchQuery = 'bolt'
        await c.performSearch()
        c._resultsStale = true
        expect(c.results.length).toBe(1)

        axios.get.mockClear()
        c.closeSelected()
        await Promise.resolve()
        expect(axios.get).toHaveBeenCalledWith('/api/search/spotlight', expect.anything())
        expect(c._resultsStale).toBe(false)
    })

    test('a 403 from the audit endpoint shows the unavailable line, not a retry error', async () => {
        const c = makeComponent()
        axios.get.mockRejectedValue({ response: { status: 403 } })

        await c.openAudit()

        expect(c.auditUnavailable).toBe(true)
        expect(c.auditError).toBe(false)
    })

    test('leaving the Audit tab keeps the last-opened marker, a plain close clears it', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows }))
        await c.openAudit()
        c.openAuditRow(rows[0])

        c.closeAudit(true)
        expect(c.auditVisited).toBe('registeredOrder:4')

        await c.openAudit()
        c.closeAudit()
        expect(c.auditVisited).toBeNull()
    })

    test('a strip remembers its own key, survives a stale reload and clears on the next selection', async () => {
        const c = makeComponent()
        axios.get.mockResolvedValue(okResponse({ rows }))
        await c.openAudit()

        c.openAuditStrip({ open: rows[0] }, { type: 'purchaseOrder', id: 1 })
        expect(c.auditVisited).toBe('purchaseOrder:1')
        expect(c._focusKey).toBe('purchaseOrder:1')

        c.markAuditStale()
        c.clearSelected()
        expect(c.auditVisited).toBe('purchaseOrder:1')

        c.openAuditRow(rows[0])
        expect(c.auditVisited).toBe('registeredOrder:4')
        c.clearSelected()
        await c.selectResult({ type: 'x', id: 2 })
        expect(c.auditVisited).toBeNull()
    })

    test('returning scrolls the visited card into view once the stale reload lands', async () => {
        const c = makeComponent()
        const card = { dataset: { key: 'purchaseOrder:1' }, focus: vi.fn(), scrollIntoView: vi.fn() }
        let cards = []
        c.$nextTick = (fn) => fn()
        c.$refs = { searchInput: { focus: vi.fn() } }
        c.$root = { querySelectorAll: () => cards }
        axios.get.mockResolvedValue(okResponse({ rows }))
        await c.openAudit()
        c.openAuditStrip({ open: rows[0] }, { type: 'purchaseOrder', id: 1 })
        c.auditStale = true

        c.closeSelected()
        expect(c._focusPending).toBe(true)
        cards = [card]
        await Promise.resolve()
        await c.loadAudit('indirect')

        expect(card.focus).toHaveBeenCalled()
        expect(card.scrollIntoView).toHaveBeenCalledWith({ block: 'center' })
        expect(c.auditVisited).toBe('purchaseOrder:1')
    })

    test('a failed link refreshes the chain and shows the message', async () => {
        const c = makeComponent()
        const el = { scrollIntoView: vi.fn(), focus: vi.fn() }
        c.$refs = { linkMsg: el }
        c.canLink = true
        c.linkRoId = 4
        c.selectedResult = { type: 'registeredOrder', id: 4 }
        c.refreshChain = vi.fn()
        axios.post = vi.fn().mockRejectedValue({ response: { data: { message: 'Gone' } } })

        await c.link('detach', 'purchaseOrder', 3)

        expect(c.linkMessage).toEqual({ ok: false, text: 'Gone' })
        expect(c.refreshChain).toHaveBeenCalled()
        expect(el.scrollIntoView).toHaveBeenCalledWith({ block: 'nearest' })
        expect(el.focus).toHaveBeenCalled()
    })

    test('a failed search sets the error flag and the next search clears it', async () => {
        const c = makeComponent()
        c.searchQuery = 'abc'
        axios.get.mockRejectedValueOnce(new Error('boom'))
        await c.performSearch()
        expect(c.searchError).toBe(true)
        expect(c.isSearching).toBe(false)

        axios.get.mockResolvedValueOnce(okResponse({ results: [] }))
        await c.performSearch()
        expect(c.searchError).toBe(false)
    })

    test('a whitespace-only query requests nothing', async () => {
        const c = makeComponent()
        c.searchQuery = '    '

        await c.performSearch()

        expect(axios.get).not.toHaveBeenCalled()
        expect(c.isSearching).toBe(false)
        expect(c.searchError).toBe(false)
    })

    test('hidden audit cards are skipped by arrow navigation and focus restore', () => {
        const c = makeComponent()
        const hidden = { dataset: { key: 'a:1' }, focus: vi.fn(), closest: () => ({}) }
        const shown = [1, 2].map(i => ({ dataset: { key: 'a:' + i }, focus: vi.fn(), closest: () => null }))
        c.$root = { querySelectorAll: () => [hidden, ...shown] }
        c.$el = shown[1]

        c.moveFocus(1)
        expect(shown[0].focus).toHaveBeenCalled()
        expect(hidden.focus).not.toHaveBeenCalled()

        c._focusKey = 'a:1'
        c.restoreFocus()
        expect(hidden.focus).not.toHaveBeenCalled()
        expect(shown[0].focus).toHaveBeenCalledTimes(2)
    })
})
