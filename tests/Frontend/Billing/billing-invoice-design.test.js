import test from 'node:test'
import assert from 'node:assert/strict'
import { createInvoicePreviewQueue, fetchInvoicePreview } from '../../../resources/js/pages/billing-invoice-design.js'

function deferred() {
    let resolve, reject
    const promise = new Promise((res, rej) => { resolve = res; reject = rej })
    return { promise, resolve, reject }
}

async function settle() {
    await new Promise(resolve => setImmediate(resolve))
}

function harness() {
    const timers = new Map()
    let id = 0
    const calls = [], published = [], states = []
    const queue = createInvoicePreviewQueue({
        render() {
            const call = deferred()
            calls.push(call)
            return call.promise
        },
        publish: result => published.push(result),
        onState: (...state) => states.push(state),
        setTimer(callback, delay) {
            assert.equal(delay, 650)
            timers.set(++id, callback)
            return id
        },
        clearTimer: key => timers.delete(key),
    })
    return {
        queue, timers, calls, published, states,
        advance() {
            const pending = [...timers.values()]
            timers.clear()
            pending.forEach(callback => callback())
        },
    }
}

test('rapid edits collapse to one preview request and manual refresh bypasses the debounce', async () => {
    const h = harness()
    h.queue.request()
    h.queue.request()
    h.queue.request()
    assert.equal(h.timers.size, 1)
    assert.equal(h.calls.length, 0)
    h.queue.request(true)
    assert.equal(h.timers.size, 0)
    assert.equal(h.calls.length, 1)
    h.calls[0].resolve('current')
    await settle()
    assert.deepEqual(h.published, ['current'])
    assert.deepEqual(h.states.at(-1), ['ready'])
})

test('edits during rendering invalidate the old result and serialize the latest request', async () => {
    const h = harness()
    h.queue.request(true)
    h.queue.request()
    h.advance()
    assert.equal(h.calls.length, 1)
    // A newer edit restarts the quiet period even if another request was ready.
    h.queue.request()
    h.calls[0].resolve('stale')
    await settle()
    assert.equal(h.calls.length, 1)
    assert.deepEqual(h.published, [])
    h.advance()
    assert.equal(h.calls.length, 2)
    h.calls[1].resolve('latest')
    await settle()
    assert.deepEqual(h.published, ['latest'])
})

test('an expired debounce during a render starts exactly one follow-up render', async () => {
    const h = harness()
    h.queue.request(true)
    h.queue.request()
    h.advance()
    h.calls[0].reject(new Error('stale failure'))
    await settle()
    assert.equal(h.calls.length, 2)
    assert.equal(h.states.some(([state]) => state === 'error'), false)
    h.calls[1].resolve('latest')
    await settle()
    assert.deepEqual(h.published, ['latest'])
})

test('a current failure retains the last good preview and a later request can recover', async () => {
    const h = harness()
    h.queue.request(true)
    h.calls[0].resolve('good')
    await settle()
    h.queue.request(true)
    h.calls[1].reject(new Error('invalid logo'))
    await settle()
    assert.deepEqual(h.published, ['good'])
    assert.deepEqual(h.states.at(-1), ['error', 'invalid logo'])
    h.queue.request(true)
    h.calls[2].resolve('corrected')
    await settle()
    assert.deepEqual(h.published, ['good', 'corrected'])
})

test('disposal prevents queued and in-flight results from changing the preview', async () => {
    const h = harness()
    h.queue.request(true)
    h.queue.request()
    h.queue.dispose()
    assert.equal(h.timers.size, 0)
    h.calls[0].resolve('obsolete')
    await settle()
    h.queue.request(true)
    assert.equal(h.calls.length, 1)
    assert.deepEqual(h.published, [])
})

test('preview POST includes unsaved fields and uploaded files without changing the save endpoint', async () => {
    const body = new FormData()
    body.append('_token', 'csrf-token')
    body.append('design[layout]', 'split')
    body.append('logo', new Blob(['logo'], { type: 'image/png' }), 'logo.png')
    const signal = new AbortController().signal
    const result = await fetchInvoicePreview('/preview', body, signal, async (url, options) => {
        assert.equal(url, '/preview')
        assert.equal(options.method, 'POST')
        assert.equal(options.credentials, 'same-origin')
        assert.equal(options.redirect, 'error')
        assert.equal(options.cache, 'no-store')
        assert.equal(options.signal, signal)
        assert.equal(options.body.get('_token'), 'csrf-token')
        assert.equal(options.body.get('design[layout]'), 'split')
        assert.equal(options.body.get('logo').name, 'logo.png')
        return new Response('%PDF-test', { headers: { 'Content-Type': 'application/pdf' } })
    })
    assert.equal(await result.text(), '%PDF-test')
})

test('invalid responses never become PDF previews and validation errors remain readable', async () => {
    const body = new FormData()
    const signal = new AbortController().signal
    const call = response => fetchInvoicePreview('/preview', body, signal, async () => response)
    await assert.rejects(call(new Response('Logo exceeds the size limit.', { status: 422 })), /Logo exceeds/)
    await assert.rejects(call(new Response('expired', { status: 419 })), /session or access/)
    await assert.rejects(call(new Response('error', { status: 500 })), /Unable to render/)
    await assert.rejects(call(new Response('<html>Login</html>', { headers: { 'Content-Type': 'text/html' } })), /did not return a PDF/)
    await assert.rejects(call(new Response('bad bytes', { headers: { 'Content-Type': 'application/pdf' } })), /invalid PDF/)
})

test('automatic preview rejects oversized logos before starting a request', async () => {
    const body = new FormData()
    body.append('logo', new Blob([new Uint8Array(256 * 1024 + 1)], { type: 'image/png' }), 'large.png')
    let called = false
    await assert.rejects(fetchInvoicePreview('/preview', body, undefined, async () => { called = true }), /256 KB/)
    assert.equal(called, false)
})