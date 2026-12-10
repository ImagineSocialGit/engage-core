# Guided message composer

## Operator contract

The composer is the shared direction for message authoring, replacing competing
editors incrementally. It presents one focused panel at a time in a large
modal-style workspace (full viewport on small screens), with Back, Next and
Save current state controls wherever applicable. Known information is supplied
by the launching surface. Unavailable capabilities must not be presented.

The intended sequence is related business context, recipients (or recipient
rules), message setup, content, reply handling if applicable, attachments if
applicable, and review. Setup supports new or previous messages, email or SMS,
and Standard or Branded email. Content authoring is keyboard-first with
accessible clickable alternatives; initial formatting is titles/subtitles,
basic text, lists, images, links, buttons and dividers. No drag-and-drop layout
builder is planned. Previous message selection will use contextual search and a
selected-message preview. Brand profiles will be filtered using contextual and
operator relevance, independently of authorization. Rendering and validation
must use the canonical Messaging paths. Delivery actions belong only to
contexts that actually authorize them; business-owned scheduling and recipient
rules stay with their owning modules.

## M1A — implemented foundation

This first slice supports **new reusable text copy** only. It uses the existing
`ReusableMessageTemplateAuthoringGuide` contributions as the executable-use
authority, filters them through module and channel availability, and groups by
module (Broadcasts is displayed as General). It does not invent a new delivery
identity for enabled modules that have not contributed reusable authoring uses.
A registered use can be supplied to the POST composer start endpoint to skip
known setup; existing module launch links are intentionally unchanged until
capability parity. Reusable copy is not bound to recipients at authoring time,
so recipient selection is absent in this slice.

The current panels are context, setup, content and review. The setup selects an
existing registered use including its channel; it does not yet offer previous
copy or brand choices. Content uses the existing token-field presenter and
plain text fields. Review is a copy check, not a rendered recipient preview.
The existing editor remains available for media and attachments. The first
workspace is a dedicated route styled like a large modal, not an overlay over
the originating page; browser/modal integration follows caller migration.

Drafts are private to the creating CRM user. Draft state is persisted separately
from published templates so incomplete copy cannot enter the reusable catalog or
runtime delivery pipeline. Navigation and explicit saving persist the submitted
panel. An availability change returns the operator to a valid context/setup
panel while retaining copy. Changing context invalidates the old authoring use;
copy remains editable and is validated against the new use at publication.
Draft updates and deletion require a matching revision under a row lock, so a
stale tab cannot silently replace newer saved work. Drafts may be resumed or
explicitly discarded; there is no automatic expiry in this slice. Unsaved
browser input is not a persisted draft; the workspace warns on departure when
possible.

Creating the message explicitly calls `CreateReusableMessageTemplateAction`.
The existing action validates tokens and creates canonical identity, immutable
version and compatibility catalog records. Draft removal and publication share
a database transaction. Repeating a successful publication request cannot
create another message from the consumed draft. No scheduling, enrollment,
provider delivery, existing version change or consent bypass is introduced.

## Remaining work

Context-specific recipient selection, previous-message selection/organization,
keyboard autocomplete and formatting, brand profiles, reply handling, media and
attachment authoring, renderer-based previews, sender selection, test sends,
delivery and scheduling, existing-message editing, and other module launchers
remain separate incremental work. Do not remove the existing editor until
functional parity and cross-module regression coverage are established.