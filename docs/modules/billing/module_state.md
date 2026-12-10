# Billing Module

Billing is an optional, universal Engage Core module with a restricted invoice operator workspace.

It owns provider-neutral pricing and money-collection state that other modules may consume without learning Stripe, Square, or another payment provider.

A concise definition:

> Billing owns price definitions, collection requirements, invoices, payment obligations, recognized payment state, and collection-provider contracts. The consuming module owns why money is owed and the workflow in which collection is presented.

## Current committed foundation

The first Billing foundation owns:

```text
billing_prices
billing_collection_requirements
billing_payment_requests
billing_payments

BillingPrice
BillingCollectionRequirement
BillingPaymentRequest
BillingPayment

BillingCollectionAmountResolver
CreateBillingPaymentRequestAction
RecordBillingPaymentAction

BillingCollectionProvider
BillingCollectionProviderRegistry
BillingCollectionRequest
BillingCollectionResult
```

Billing directly depends only on Core.

Consuming modules continue to present their own price, deposit, payment, or balance state inside their workflows. Billing now provides its own restricted invoice workspace for direct billing operations.

## Price and collection are separate concepts

A price answers:

```text
What does this thing cost?
```

A collection requirement answers:

```text
How much, if anything, must be collected now?
```

A billable subject may therefore have a price without automatically having an online collection requirement.

The current collection modes are:

```text
none
full
fixed_deposit
percentage_deposit
pay_later
```

Examples:

```text
Free
  total: $0
  mode: none
  due now: $0

Full payment
  total: $60
  mode: full
  due now: $60

Fixed deposit
  total: $4,000
  mode: fixed_deposit
  fixed amount: $500
  due now: $500
  balance after deposit: $3,500

Percentage deposit
  total: $1,000
  mode: percentage_deposit
  percentage: 25%
  due now: $250
  balance after deposit: $750

Pay later
  total: $150
  mode: pay_later
  due now: $0
  outstanding: $150
```

Percentages are stored as basis points so 25% is `2500`.

Money is stored in integer minor units (`*_cents`) plus a three-letter currency code. Billing does not use floating-point money.

## Payment request snapshot

`BillingPaymentRequest` is the runtime obligation snapshot.

It copies the price total, collection mode, and amount due now at creation time. Later edits to the reusable `BillingPrice` or `BillingCollectionRequirement` do not rewrite an existing payment request.

The request may link to:

```text
Contact
optional polymorphic context
```

The context is intentionally generic. A later Scheduling bridge may use a BookingHold or Appointment without Billing importing Scheduling. Another module may contribute a different context without adding its columns to Billing.

A payment request tracks:

```text
total_cents
due_now_cents
paid_cents
```

The difference between immediate collection and remaining balance stays explicit:

```text
immediate remaining
    max(0, due_now_cents - paid_cents)

outstanding balance
    max(0, total_cents - paid_cents)
```

For a deposit, satisfying the immediate collection requirement does not falsely mark the whole obligation settled.

## Provider boundary

Payment providers are integrations/adapters, not Billing modules.

A provider implements:

```text
BillingCollectionProvider
```

and is registered under:

```text
billing.collection_providers
```

Billing supplies provider-neutral collection input/output DTOs. A future Stripe package may create Checkout Sessions or PaymentIntents and return a provider identity plus redirect URL through that contract.

Billing must not contain:

```text
Stripe SDK calls
Square SDK calls
provider secrets
webhook signature verification
card data
provider-specific payment-method state
```

`RecordBillingPaymentAction` is the public reconciliation seam for provider adapters to persist recognized payment state idempotently by provider/external identity.

## Operator-management direction

The Billing invoice workspace owns direct invoice authoring. Other provider-backed money operations are still subject to their own explicitly approved contracts and workflows.

For an approved workflow, the normal direction is:

```text
common business operation
    -> consuming Engage Core workflow, or a later justified Billing operator surface
    -> Billing/provider-neutral action contract
    -> configured collection/payment provider
    -> authoritative provider execution
    -> provider result reconciled into Billing
```

Potential future Core-managed operations include straightforward actions such as collecting an amount, issuing a simple refund, or changing/canceling a subscription **only after** the corresponding Billing domain and provider-neutral contracts are explicitly approved and implemented.

Provider administration should remain external for concerns such as:

```text
account identity/KYC
banking and payout setup
provider account billing
legal/compliance agreements
tax registration/provider tax administration
advanced fraud/risk configuration
rare provider-specific payment-routing/infrastructure settings
```

The goal is not to reproduce a payment provider dashboard. It is to keep ordinary business work inside the owning Engage Core workflow when Core can represent the intent safely, while the configured provider remains authoritative for transaction execution and provider-owned state.

The deferred-capability list below remains authoritative for what Billing does **not** implement yet.

## Scheduling boundary

Scheduling owns:

```text
Appointment Types
availability
hosts/resources
booking holds
appointment lifecycle
time/capacity
```

Billing owns:

```text
price
collection requirement
payment obligation
payment state
```

This foundation does not make Scheduling depend on Billing.

A later optional Scheduling/Billing bridge may associate a BookableService with a Billing price and require the payment request's immediate amount to be satisfied before the reservation/confirmation transition that the product chooses to gate.

Scheduling must remain fully usable when Billing is disabled.

## Commerce boundary

Commerce remains the owner of:

```text
catalog/product identity
Commerce offers
provider-backed storefront state
Commerce orders
Commerce checkout orchestration
purchase history
inventory effects
```

Commerce does not depend on Billing in this foundation.

Commerce's existing provider checkout/payment roles describe its product/order provider ecosystem. They are not a reason to make Billing own Commerce orders or to make Commerce the generic payment system for Scheduling.

Any future Commerce use of Billing must be an explicit integration decision rather than an implicit shared-table dependency.

## Portal boundary

Portal owns customer authentication and customer account context.

Billing does not depend on Portal. A Portal-facing payment surface may later be contributed through public integration seams while Billing continues to use Core Contact identity and provider-neutral payment records.

## Invoice authoring and issuance

`BillingInvoice` is the document and authoring aggregate. A draft stores ordered fixed-fee lines, issuer and recipient details, payment instructions without a due date. The first workflow accepts USD amounts with two decimal places; inputs are converted to integer cents and totaled on the server. Client `config/billing.php` provides initial issuer and terms defaults. The Billing settings workspace persists one client-local issuer profile, payment terms, branding and saved fixed-fee service presets. Settings override initial config for new drafts only; draft edits do not affect previously issued invoices. Customer selection uses Core Contact visibility. An issued invoice's recipient details remain a snapshot even when the Contact changes or is removed.

`SaveBillingInvoiceDraftAction` is the draft authoring seam; `IssueBillingInvoiceAction` locks the draft and atomically creates its own Billing price, explicit pay-later requirement and one existing `BillingPaymentRequest` linked to the invoice context. The stable `INV-` number derives from the persisted invoice ID (unique within the client database; gaps are permitted). Issuance is idempotent and never calls a payment provider. New drafts and newly issued invoices have no due date. Previously issued due dates are retained only as historical document facts; they are not used to classify or enforce payment. Legacy draft due dates are cleared when saved or issued. Existing default due periods are retained in the database but ignored. Issued authoring facts cannot be changed through the draft action or workspace.

The payment request is the only balance authority. Draft, outstanding and paid presentation is derived from issuance and recognized settlement; no age-based status or duplicate payment totals exist. Pay-later has no immediate checkout amount; online payment collection, sending and voiding require later explicit contracts. Do not call issuance “sent”.

The CRM routes and navigation require `billing.invoices.manage`. The same capability authorizes manual reconciliation and correction of all invoice records; there is no separate permission for these operations in this first workflow. This is an explicit global invoice-access capability (including historical recipient snapshots); granting it is distinct from Contact visibility, which still limits selection and draft editing/issuance. Owner/admin wildcard roles receive it by default. Authenticated invoice reads use the protected-data read audit. No customer/Portal surface is introduced.

The reusable invoice document Blade template supplies operator preview, browser printing, and a server-rendered PDF download for issued invoices. The client-local settings record stores a bounded raster logo (normalized PNG) and hex accent; branding is copied at draft creation, not dynamically resolved from later settings. Existing invoices with null branding render neutrally. Saved services are authoring presets copied into editable fixed-fee lines; they are not Commerce products or Billing receivables. Existing records without the optional `parameterized` flag are literal fixed descriptions. Services can have an optional display name and explicitly opt into `{{variable}}` description placeholders (one to eight distinct names, lowercase ASCII letters/digits/underscores, starting with a letter, at most 32 characters per name; no other braces in parameterized descriptions). The shared line-item editor substitutes variables before submission: one variable accepts a newline-separated list and creates one line per nonblank value, while multiple variables accept a value for each variable for one line at a time. Substitution is literal, not recursive. Each line can be duplicated with a count of additional copies. Insertion is all-or-nothing at the existing 50-line limit. All generated lines are independently editable, and the existing server-side snapshot validator remains authoritative for descriptions and integer-cent amounts. The stored invoice and schedule contain ordinary resolved line items, never live references to templates. Changes to saved services do not rewrite existing invoices or schedules. The PDF endpoint uses the same invoice capability and protected-record read audit as the print endpoint. Dompdf renders a CSS-compatible Blade document with no remote resources or executable PHP/JavaScript; temporary files and font cache are private to the render and removed on completion. PDFs are generated on demand, not durably retained; immutable historical PDF bytes and automated delivery are deferred. Billing requires the root Composer dependency `dompdf/dompdf` and GD for raster normalization; DOM and mbstring are renderer requirements. Deploy the reviewed Composer lock with normal infrastructure release preparation; do not run Composer updates on production hosts.

## Invoice document design

Billing Settings links to a dedicated invoice design workspace. The operator selects a bounded layout (classic, split header or centered), PDF-compatible typography, spacing and line-table style; configures the accent and normalized raster logo; adds plain-text header and footer notes; and chooses whether each party's email and address are shown. Names, invoice identity, line amounts and totals remain part of the document. Business identity and payment instructions remain general Billing settings, not duplicate design fields. No arbitrary CSS, HTML, remote assets or user-defined executable templates are accepted. The design endpoint updates only branding and the general settings endpoint preserves design options (legacy color/logo submissions remain supported). Both writers lock the same settings singleton.

The design options are stored within the existing branding JSON. Missing options resolve to the original default layout. Newly authored drafts and arrangements snapshot the full branding payload; existing drafts, issued invoices and established arrangements keep their original snapshot, including future invoices generated from an established arrangement. A design save never rewrites history. The design workspace's sample uses saved issuer and terms and fictional recipient/services; unsaved design controls can be previewed or downloaded through a non-mutating POST. Preview renders a clearly labeled, non-persisted sample using the same PDF renderer and document as real invoices, with no payment obligation or actual customer record. Real PDF downloads still require an issued invoice. Both preview and design editing require the existing Billing capability and module gate; responses are private and not cached. The PDF is the main workspace, with a hideable independently scrolling settings card, sticky controls and a full-height native PDF viewer. Unsaved changes automatically request a debounced preview; only one automatic render runs at a time, stale results are ignored, and a failed render leaves the last successful preview visible. Explicit refresh, open and download actions remain available. The surrounding editor is not reloaded; internal PDF scroll and zoom behavior is owned by the browser and may reset on regeneration. Saving remains explicit. Delivery attachments and durable PDF archival remain separate future work.

## Manual invoice reconciliation

`ReconcileInvoicePaymentAction` records funds already received against an issued invoice's existing payment request, using the reserved internal payment identity `manual_invoice`. The operator supplies a positive USD amount, method, client-local date received, external reference (required if configured for the selected method) and optional notes. Manual payment methods are client-local records with immutable keys, configurable labels, active flags, order and reference requirements. Standard methods are initialized once by migration, not enforced as a fixed list. No methods are deleted through the UI. New receipts snapshot the chosen label; legacy receipts use their original fixed labels. Exact retries are evaluated against original receipt facts before current method availability, so renaming or disabling a method does not break idempotency. No processor integration is enabled by these settings. Record the actual receipt date (no future dates); it may precede issuance. A submitted UUID scoped to the invoice makes exact retries idempotent. Reuse with different receipt facts is rejected, including after a reversal. The action locks the invoice and its obligation, checks the current outstanding balance, then calls `RecordBillingPaymentAction`. Existing provider payments and manual payments share the same authoritative balance and overpayment constraint. No funds are transferred.

Only a successful manually recorded entry can be reversed through this workspace. Reversal is a bookkeeping correction, not a refund or a change to invoice face value. It transitions the existing entry to canceled with original payment facts intact and adds the correcting operator, timestamp and required reason to its metadata; the original recording operator and timestamp are also preserved. Exact reversal retries are no-ops; a different reversal cannot overwrite the correction. Replaying the original receipt cannot reactivate a reversed entry. Use a new receipt entry if necessary. Provider-owned payments remain read-only in this UI; provider adapters must not use the reserved manual identity. History includes existing provider payment status and amount without displaying arbitrary provider metadata. No separate payment table or duplicate balance is introduced.

Invoice status is derived: draft, outstanding or paid. Partially paid is a filter and balance condition within outstanding, not a separate lifecycle status. Invoice age and previous due dates do not affect these states. Issued document snapshots and original face value remain unchanged. Payment history and current balance are operator-workspace data, not an amended invoice PDF or receipt.

## Invoice schedules and installment billing

One-time invoices keep the existing draft/issue workflow. A recurring arrangement or finite installment arrangement uses the same validated authoring snapshot (USD fixed-fee services, issuer, recipient, terms and branding). Creating an arrangement saves a paused schedule rather than issuing an invoice. Operators review the next twelve scheduled dates and amounts, then explicitly activate. Active or paused arrangements can be edited in the shared invoice authoring workspace. Before the first issuance, the type, cadence, dates, services, amounts and installment count can change. After issuance, recurring services/prices and future timing can change; installment line items, agreed amount, installment count and arrangement type remain fixed, while future timing and invoice-party details/terms can change. The original customer, timezone and branding remain unchanged. Saving does not activate or pause the arrangement. Completed and canceled arrangements cannot be edited. A revision fingerprint and the generator's schedule row lock reject stale forms, including issuance during editing. Timing changes explicitly replace the remaining cadence (including any missed dates) with a current/future anchor after the last issued occurrence; unchanged timing keeps the existing cursor and anchor, including missed dates. The recurrence JSON may store a new anchor and the lifetime sequence offset at the time of revision; existing recurrence records without these attributes retain their original anchor. Invoice sequence numbering and installment allocation continue from the original lifetime sequence. No existing issued invoice or payment obligation is modified by arrangement editing.

`BillingScheduleCalendar` is the date-only recurrence authority. Intervals are 1–120 days, weeks or months from the original anchor (three months is quarterly, twelve months is annual). Month intervals shorten to the last day of a shorter month, then return to the original anchor day. Recurring schedules also accept up to 24 distinct explicit annual MM-DD dates; February 29 is skipped in non-leap years. The first occurrence is on or after the start; an optional end date is inclusive. The schedule snapshots the client timezone at creation. For installments, the start and interval determine 2–120 occurrences, without a separate end date. Installments split the agreed total and each service in integer cents, allocating remainder cents across successive installments; zero-share lines are omitted and the total must permit at least one cent per installment. A recurring arrangement uses the full template amount each occurrence. The actual issue date remains the date on which Billing issues the invoice; its separate scheduled date identifies the original occurrence. Dates are not payment deadlines.

`billing:generate-scheduled-invoices` is registered only by the Billing provider and scheduled every five minutes through the existing Laravel scheduler. It scans active arrangements and issues up to 24 eligible occurrences per schedule per invocation. A paused schedule does not advance. Resume catches up all missed occurrences (including those during downtime or pause), subject to the per-invocation cap; cancellation never issues further occurrences. A deleted or unavailable Contact pauses generation; a manager must explicitly reactivate if the Contact becomes available again. Schedule cursor advancement, the invoice and its obligation commit together in a transaction; locking the schedule plus unique date/sequence constraints prevent duplicate generation even with overlapping runs. Failed occurrences roll back, are reported using schedule ID and exception type, and remain eligible for retry. The existing invoice issuance action creates each payment obligation. No additional queue worker, environment setting or external service is required; the existing scheduler must be operational. Issuance is not delivery or payment collection.

The schedule workspace uses the existing global Billing invoice-management capability and protected-data read audit. Contact visibility restricts initial customer selection, arrangement editing and activation; background issuance follows the approved active schedule, not the initiating user's subsequent access state. Schedule totals are calculated from linked invoices and their authoritative payment requests: invoiced, paid and outstanding issued amounts are distinct from the not-yet-invoiced installment commitment. Cancellation stops future billing without voiding invoices or changing payment records. No separate balance ledger, mandatory due date, Commerce dependency, Jobs/Contracts/Estimates dependency or subscription charging engine is introduced.

## Deferred capabilities

Do not add these until an approved workflow requires them:

```text
durable invoice delivery and archival PDF bytes
invoice voiding and credit notes
online invoice collection
configurable unpaid-invoice reminders
subscriptions
tax calculation
discount engines
accounting/general ledger
stored payment methods
multi-currency conversion
refund-detail workflow
chargebacks/disputes
customer Billing workspace
```

Refund and dispute provider behavior belong to later explicit contracts rather than being guessed into the first foundation.

## Migration ownership

Billing owns:

```text
database/migrations/modules/billing
```

Billing is not enabled by default, but is already selected by existing clients. Invoice, settings, manual method and schedule schema upgrades preserve the original foundation migration and existing payment obligations. The due-date compatibility migration makes legacy date and period fields nullable without backfilling or modifying issued rows; rollback to mandatory dates is refused if undated rows exist. Use the module-aware installation/migration lifecycle for enabled clients.