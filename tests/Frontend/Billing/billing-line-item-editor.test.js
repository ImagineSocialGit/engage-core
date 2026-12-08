import assert from 'node:assert/strict'
import test from 'node:test'
import billingLineItemEditor from '../../../resources/js/pages/billing-line-item-editor.js'

const fixed = { name: '', description: 'Fixed service {{literal}}', amount: '12.50', variables: [] }
const hosting = { name: 'Hosting', description: '{{domain}} — Site hosting and updates', amount: '10.00', variables: ['domain'] }
const license = { name: 'License', description: '{{product}} for {{client}} ({{product}})', amount: '5.25', variables: ['product', 'client'] }

function editor(lines = [{ description: '', amount: '' }]) {
    const state = billingLineItemEditor(lines, [fixed, hosting, license])
    state.init()
    return state
}

function facts(state) {
    return state.lines.map(({ description, amount }) => ({ description, amount }))
}

test('one-variable service expands pasted lines into independently editable items and removes the initial blank', () => {
    const state = editor()
    state.choose('1')
    state.values[0] = ' example.com\r\n\nexample.org\nexample.net '
    state.addSaved()
    assert.deepEqual(facts(state), ['example.com', 'example.org', 'example.net'].map(domain => ({ description: `${domain} — Site hosting and updates`, amount: '10.00' })))
    assert.equal(state.total(), '$30.00')
    assert.equal(new Set(state.lines.map(line => line.id)).size, 3)
    assert.deepEqual(state.values, [''])
    state.lines[0].amount = '11.25'
    assert.equal(state.lines[1].amount, '10.00')
    assert.equal(state.total(), '$31.25')
})

test('fixed templates stay literal and multiple variables replace repeated names without recursive expansion', () => {
    const state = editor()
    state.choose('0')
    state.addSaved()
    state.choose('2')
    state.values = ['$& {{client}}', 'Acme']
    state.addSaved()
    assert.deepEqual(facts(state), [
        { description: fixed.description, amount: fixed.amount },
        { description: '$& {{client}} for Acme ($& {{client}})', amount: '5.25' },
    ])
    assert.equal(state.total(), '$17.75')
})

test('missing values, overlong descriptions and excessive batches leave all existing rows intact', () => {
    const state = editor([{ description: 'Existing', amount: '2.00' }])
    const before = facts(state)
    state.choose('2')
    state.values = ['App', '']
    state.addSaved()
    assert.ok(state.error)
    assert.deepEqual(facts(state), before)
    state.choose('1')
    state.values[0] = 'x'.repeat(500)
    state.addSaved()
    assert.ok(state.error)
    assert.deepEqual(facts(state), before)
    state.values[0] = Array.from({ length: 50 }, (_, i) => `site${i}.test`).join('\n')
    state.addSaved()
    assert.ok(state.error)
    assert.deepEqual(facts(state), before)
    state.values[0] = Array.from({ length: 49 }, (_, i) => `site${i}.test`).join('\n')
    state.addSaved()
    assert.equal(state.error, '')
    assert.equal(state.lines.length, 50)
    assert.equal(state.remaining, 0)
})

test('duplication inserts exactly the requested additional independent rows and never silently truncates', () => {
    const state = editor([{ description: 'A', amount: '10.01' }, { description: 'B', amount: '2.00' }])
    state.lines[0].copies = '3'
    state.duplicate(0)
    assert.deepEqual(facts(state).map(line => line.description), ['A', 'A', 'A', 'A', 'B'])
    assert.equal(new Set(state.lines.map(line => line.id)).size, 5)
    assert.equal(state.total(), '$42.04')
    state.lines[1].description = 'Edited copy'
    assert.equal(state.lines[0].description, 'A')
    state.lines[0].copies = '46'
    state.duplicate(0)
    assert.ok(state.error)
    assert.equal(state.lines.length, 5)
    state.lines[0].copies = '1e1'
    state.duplicate(0)
    assert.ok(state.error)
    assert.equal(state.lines.length, 5)
    state.lines[0].copies = '45'
    state.duplicate(0)
    assert.equal(state.lines.length, 50)
    state.addBlank()
    assert.equal(state.lines.length, 50)
    state.remove(0)
    assert.equal(state.lines.length, 49)
    assert.equal(state.remaining, 1)
})

test('a blank editor can accept exactly fifty entries in one operation', () => {
    const state = editor()
    state.choose('1')
    state.values[0] = Array.from({ length: 50 }, (_, i) => `site${i}.test`).join('\n')
    state.addSaved()
    assert.equal(state.lines.length, 50)
    assert.equal(state.total(), '$500.00')
})