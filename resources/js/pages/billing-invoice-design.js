const PREVIEW_DELAY = 650
const PDF_FRAGMENT = '#view=Fit'

// One render at a time. A newer edit invalidates the result of an in-flight
// render; it does not start another expensive server render until that one ends.
export function createInvoicePreviewQueue({ render, publish, onState, delay = PREVIEW_DELAY, setTimer = setTimeout, clearTimer = clearTimeout }) {
    let revision = 0
    let timer = null
    let ready = false
    let running = false
    let disposed = false

    async function pump() {
        if (disposed || running || !ready) return
        ready = false
        running = true
        const current = revision
        onState('rendering')
        try {
            const result = await render()
            if (!disposed && current === revision) {
                publish(result)
                onState('ready')
            }
        } catch (error) {
            if (!disposed && current === revision) onState('error', error instanceof Error ? error.message : 'Unable to render preview.')
        } finally {
            running = false
            if (ready && !disposed) void pump()
        }
    }

    return {
        request(immediate = false) {
            if (disposed) return
            revision++
            ready = false
            if (timer !== null) clearTimer(timer)
            timer = null
            onState('pending')
            if (immediate) {
                ready = true
                void pump()
            } else {
                timer = setTimer(() => {
                    timer = null
                    ready = true
                    void pump()
                }, delay)
            }
        },
        dispose() {
            disposed = true
            ready = false
            if (timer !== null) clearTimer(timer)
            timer = null
        },
    }
}

export async function fetchInvoicePreview(url, body, signal, fetcher = fetch) {
    const logo = body.get('logo')
    if (logo instanceof Blob && logo.size > 256 * 1024) {
        throw new Error('The logo must be 256 KB or smaller.')
    }
    const response = await fetcher(url, {
        method: 'POST', body, signal, credentials: 'same-origin', cache: 'no-store',
        redirect: 'error', headers: { Accept: 'application/pdf' },
    })
    if (response.status === 422) {
        throw new Error((await response.text()).trim().slice(0, 1000) || 'Check the design settings and try again.')
    }
    if (!response.ok) {
        throw new Error(response.status === 419 || response.status === 401 || response.status === 403
            ? 'Your session or access has expired. Reload the editor before continuing.'
            : 'Unable to render preview. Try again.')
    }
    if (response.headers.get('Content-Type')?.split(';')[0].trim().toLowerCase() !== 'application/pdf') {
        throw new Error('The server did not return a PDF. Reload the editor or try again.')
    }
    const pdf = await response.blob()
    if (await pdf.slice(0, 5).text() !== '%PDF-') throw new Error('The server returned an invalid PDF.')
    return pdf
}

export default function initializeBillingInvoiceDesign() {
    const workspace = document.querySelector('[data-invoice-design-workspace]')
    if (!workspace || workspace.dataset.enhanced === 'true') return

    const toolbar = workspace.querySelector('.billing-design-toolbar')
    const form = workspace.querySelector('[data-design-form]')
    const frame = workspace.querySelector('[data-design-preview]')
    const toggle = workspace.querySelector('[data-design-toggle]')
    const panel = workspace.querySelector('[data-design-panel]')
    const close = workspace.querySelector('[data-design-close]')
    const status = workspace.querySelector('[data-design-status]')
    const errorText = workspace.querySelector('[data-design-preview-error]')
    const previewButton = workspace.querySelector('[data-design-refresh]')
    if (!toolbar || !form || !frame || !toggle || !panel || !close || !status || !errorText || !previewButton) return

    const abort = new AbortController()
    let objectUrl = null
    let saving = false

    function setPanel(open, restoreFocus = false) {
        panel.hidden = !open
        workspace.dataset.panelOpen = String(open)
        toggle.setAttribute('aria-expanded', String(open))
        toggle.textContent = open ? 'Hide settings' : 'Show settings'
        if (!open && (restoreFocus || panel.contains(document.activeElement))) toggle.focus({ preventScroll: true })
    }

    function setState(state, message = '') {
        const labels = {
            pending: 'Changes pending…', rendering: 'Rendering PDF…', ready: 'Preview up to date', error: 'Preview not updated',
        }
        status.textContent = labels[state]
        frame.setAttribute('aria-busy', String(state === 'pending' || state === 'rendering'))
        errorText.hidden = state !== 'error'
        errorText.textContent = state === 'error' ? `${message} The last preview is unchanged.` : ''
    }

    const queue = createInvoicePreviewQueue({
        async render() {
            if (!form.checkValidity()) throw new Error('Complete the required design settings.')
            return fetchInvoicePreview(previewButton.formAction, new FormData(form), abort.signal)
        },
        publish(pdf) {
            const nextUrl = URL.createObjectURL(pdf)
            const previousUrl = objectUrl
            objectUrl = nextUrl
            // The surrounding workspace and settings panel are never reloaded.
            // Native PDF viewers own their own internal scroll and zoom state.
            frame.src = nextUrl + PDF_FRAGMENT
            if (previousUrl !== null) URL.revokeObjectURL(previousUrl)
        },
        onState: setState,
    })

    function requestPreview() {
        if (!saving) queue.request()
    }

    toggle.addEventListener('click', () => setPanel(panel.hidden))
    close.addEventListener('click', () => setPanel(false, true))
    workspace.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !panel.hidden && panel.contains(event.target)) {
            event.preventDefault()
            setPanel(false, true)
        }
    })
    form.addEventListener('input', requestPreview)
    form.addEventListener('change', requestPreview)
    form.addEventListener('submit', event => {
        if (event.submitter === previewButton) {
            event.preventDefault()
            queue.request(true)
        } else if (!event.submitter || event.submitter.dataset.designSave !== undefined) {
            // Only an explicit save (or implicit form submission) persists settings.
            // Native download/open submissions use a separate browsing context.
            saving = true
            queue.dispose()
            abort.abort()
        }
    })

    // The toolbar may wrap at narrower widths or with longer translations.
    const updateToolbarOffset = () => workspace.style.setProperty(
        '--billing-design-toolbar-offset', `${Math.ceil(toolbar.getBoundingClientRect().height + 12)}px`,
    )
    const resizeObserver = typeof ResizeObserver === 'function' ? new ResizeObserver(updateToolbarOffset) : null
    resizeObserver?.observe(toolbar)
    workspace.dataset.enhanced = 'true'
    updateToolbarOffset()
    setPanel(workspace.dataset.hasErrors === 'true' || window.matchMedia('(min-width: 1200px)').matches)
    if (workspace.dataset.hasOldInput === 'true') queue.request(true)

    window.addEventListener('pagehide', event => {
        if (event.persisted) return
        resizeObserver?.disconnect()
        queue.dispose()
        abort.abort()
        if (objectUrl !== null) URL.revokeObjectURL(objectUrl)
    })
    // A successful native form submission can leave this page in the back/forward
    // cache. Reload only in that case, so the editor gets a fresh queue and settings.
    window.addEventListener('pageshow', event => {
        if (event.persisted && saving) window.location.reload()
    })
}