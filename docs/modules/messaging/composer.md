# Guided message composer

## Operator contract

The composer is the shared direction for message authoring, replacing competing
editors incrementally. It presents one focused panel at a time in a large
modal-style workspace (full viewport on small screens), with Back, Next and
Save current state controls wherever applicable. Known information is supplied
by the launching surface. Unavailable capabilities must not be presented.

The intended sequence is related business context and creation method, recipients
(or recipient rules) where meaningful, existing-message selection or message
purpose/channel/style, content, reply handling if applicable, attachments if
applicable, and review. Available channels and Standard or Branded email
choices depend on context. Previously visited panels are directly navigable;
changes must be saved and incompatible downstream choices invalidated.
Contributed context and purpose guidance must use ordinary business language,
not internal delivery or automation classifications. Content authoring is
keyboard-first with accessible clickable alternatives; initial formatting is titles/subtitles,
basic text, lists, images, links, buttons and dividers. No drag-and-drop layout
builder is planned. Previous message selection will use contextual search and a
selected-message preview. Brand profiles will be filtered using contextual and
operator relevance, independently of authorization. Rendering and validation
must use the canonical Messaging paths. Delivery actions belong only to
contexts that actually authorize them; business-owned scheduling and recipient
rules stay with their owning modules.

## Implemented foundation (M1A–M1B1)

The current composer supports new reusable text copy and independent copies of
compatible published text messages. `ReusableMessageTemplateAuthoringGuide`
remains the executable-use authority, filtered by explicit module enablement
and channel availability. Its option contributions also carry opt-in standalone
visibility, context labels/examples and grouped purpose labels/examples. The
contributing module owns these descriptions. A module may expose contextual
uses without appearing in the standalone selector (Routes is an example).
Broadcasts contributes the General context. Campaigns and Webinars contribute
only the reusable purposes actually supported by their current registered uses.
Billing, Forms, Commerce and Scheduling contribute reusable authoring uses
through optional module integration bridges. The Donations package contributes
its own uses when Messaging is enabled. Each use has a distinct catalog group
and selection context; new transactional copy is authored with Email only,
except Scheduling, which reuses its existing Email/SMS availability and
appointment token context. New business contexts expose explicit registered
contact and business fields, not arbitrary metadata. These contracts authorize
creation and selection of reusable copy, not a new executable delivery route.
Business modules must supply the actual recipient, business-record token values,
consent checks, timing and attachments when delivery integration is implemented.
No automated delivery, tax receipt generation or invoice attachment is enabled
by adding these options.

A registered use can be supplied to the POST composer start endpoint to skip
known setup. Billing, Forms, Commerce, Scheduling and Donations also have
context-prefilled launch buttons: they leave creation method and purpose to the
operator and do not bind a recipient or business record.
Reusable copy is not bound to recipients at authoring time, so there is no
recipient picker in this flow yet. Recipient selection and delivery-enabled
launch modes require the existing recipient and delivery pathways to be wired
explicitly; do not collect recipient data that the publication action discards.

The current panels are context/creation method, setup (purpose and channel) or
existing-message selection, content and review. The previous-message picker
uses the existing reusable catalog baseline with database filtering, pagination,
search and a selected-copy preview. One candidate represents one current
published version of an active reusable identity, not its delivery history.
Only unbound catalog entries matching the selected context's registered
use and channel/purpose/scope/dispatch contract are eligible. Plain subject/body
or SMS text in the supported renderer is copied; advanced payloads are visibly
unavailable until the composer can preserve and edit them completely. Copying
creates an independent draft and, on publication, a new message identity. It
never edits the original; selecting the same already-copied version again
preserves draft edits. A source version that changed before selection must be
reselected; a copy already saved is independent of later source changes.
Brand choices, richer formatting, usage-ranking and archive management remain
future work. Content uses the existing token-field presenter and plain text
fields; Review remains a copy check rather than a rendered recipient preview.
The existing editor remains available for advanced authoring. The workspace is
still a dedicated modal-style route rather than an overlay over the originating
page; browser/modal integration follows caller migration.

Drafts are private to the creating CRM user. Draft state is persisted separately
from published templates so incomplete copy cannot enter the reusable catalog or
runtime delivery pipeline. Navigation and explicit saving persist the submitted
panel. An availability change returns the operator to a valid context/setup
panel while retaining copy. Changing context invalidates the old authoring use;
copy remains editable and is validated against the new use at publication.
Visited panels, creation method and partial purpose/channel choices are stored
with the draft. Changing context, method or purpose/channel invalidates later
visited panels; retained copy can be edited again. Clicking a visited step
submits the current panel, rejects unvisited/forged jumps, and cannot bypass
missing prerequisites. Preexisting drafts default to new-message mode and
infer visited panels from the previous linear flow.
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

Delivery-enabled recipient selection, broader previous-message compatibility
and organization, keyboard autocomplete and formatting, brand profiles, reply handling, media and
attachment authoring, renderer-based previews, sender selection, test sends,
delivery and scheduling, existing-message editing, and other module launchers
remain separate incremental work. Do not remove the existing editor until
functional parity and cross-module regression coverage are established.