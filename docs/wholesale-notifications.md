# W13: wholesale notifications, disabled before live verification

This is a local implementation of application receipt/decision, enquiry receipt
and explicitly published quote notifications. **No live message or deliverability
test has been sent. Delivery remains disabled.** No production change, deployment,
DNS change or permission to contact real people is implied.

## Before live enablement

The existing supported transport is `Maruderm_SMTP_Configurator`, loaded by
`maruderm-transactional-emails.php`. It configures `wp_mail` with authenticated
SSL SMTP. W13 adds no replacement transport or retail mail filters.

Private local inventory on 2026-11-15 found no configured SMTP host, port,
username, password, sender email/name or wholesale staff recipient. The ignored
backend env and WordPress configuration contain no transactional SMTP settings;
the installed marketing plugin is not a transactional transport. These are local
findings, not claims about production. No address, secret or sender was guessed,
borrowed from another project, printed or committed.

Before any live enablement the owner must:

1. Privately approve the actual wholesale staff destination and sender identity.
   Configure `MARUDERM_WHOLESALE_STAFF_EMAIL` and the existing project constants
   `MARUDERM_SMTP_HOST`, `MARUDERM_SMTP_PORT`, `MARUDERM_SMTP_USERNAME`,
   `MARUDERM_SMTP_PASSWORD`, `MARUDERM_SMTP_FROM_EMAIL`,
   `MARUDERM_SMTP_FROM_NAME` in the backend's approved private configuration.
   Reuse the supported existing transport without altering retail behavior.
2. Verify the intended target environment's credentials, SSL transport, sender
   authorization and domain deliverability (including SPF/DKIM/DMARC as relevant).
   Obtain explicit permission for an agreed controlled test recipient and inspect
   provider/inbox evidence. A successful `wp_mail()` return alone is insufficient.
3. Record a UTC activation cutoff using `MARUDERM_WHOLESALE_MAIL_AFTER` in exact
   `YYYY-MM-DDTHH:MM:SSZ` format to exclude historical source events.
4. Only after that evidence set the strictly boolean
   `MARUDERM_WHOLESALE_MAIL_VERIFIED` and `MARUDERM_WHOLESALE_MAIL_ENABLED` to
   `true`. Missing/false flags, incomplete transport, invalid sender/recipient,
   invalid port or absent/invalid cutoff keep delivery disabled. Confirm WP-Cron
   executes in the release environment. W16 owns deployment prerequisites.

No private values or enabled defaults are supplied in source. Disabled events
never automatically drain when enablement changes. An authorized staff member
may explicitly submit an eligible disabled event after configuration; the cutoff
and current source/access checks still apply. Do not use a past cutoff to create
an unapproved historical mailing.

## Events, privacy and localization

Application receipts have separate staff/customer events. Decisions notify the
customer for approved/rejected/revoked application revisions. Enquiry receipts
have separate staff/customer events. Only explicit manager **Send saved draft**
creates a customer quote notification; saving a Draft does not.

Event identities use kind, customer ID, source ID and source revision. Application
revision UUIDs, persisted enquiry IDs and Sent quote versions are stable. Locale
changes or rereading sources cannot create another event. Application copy uses
the customer's WordPress profile locale (`ru` or Ukrainian default); enquiry and
quote copy use the original enquiry's explicit UK/RU language. Application email
language does not infer a frontend route or browser session preference.

Customer mail contains a localized subject and an authenticated
`https://maruderm.sale[/ru]/account` or `/account/enquiries/{id}` link. No quote
prices, internal notes, customer business details, bearer tokens, password links
or email query parameters enter mail. Staff receives the existing authenticated
WordPress review destination. The private account still enforces fresh approval
and ownership; email never grants access. A queued superseded application state
is suppressed. Private enquiry/quote notices require current approved access;
quote notices additionally re-read the exact persisted Sent version.

## Durable fencing and failure handling

`maruderm_wholesale_mail_{sha256}` options (autoload disabled) hold only event
references, locale, state, timestamp and attempt count. The unique database option
name prevents duplicate event creation. Only the unique creator schedules a
single WP-Cron event. The existing per-customer database advisory lock serializes
workers with application decisions and quote publication.

Before invoking transport, dispatch reads the event again, validates current
source state/access and durably saves `submitting`. It sends only after exact
read-back. On acceptance the state is `submitted`, which means transport accepted
and **does not prove delivery**. A false return is `failed`. A thrown transport is
`uncertain`; a crash or lost final receipt remains `submitting`. Neither state can
automatically retry. Transport invocation is tracked separately from mutable
receipt state: a thrown final receipt write after transport acceptance remains
uncertain, even if its in-memory state already says submitted. If recording
uncertainty also fails, the existing durable submitting/submitted fence remains
nonretryable. This favors preventing duplicate messages over claiming
exactly-once delivery, which SMTP cannot guarantee.

The WooCommerce **Оптові сповіщення / Оптовые уведомления** page requires the
existing wholesale-review capability, uses no-cache headers and offers paginated
safe event/status references. POST-only retries require that capability, an
exact event-bound WordPress nonce and the full enable gate. Only queued,
disabled, failed or scheduling-failed records can be explicitly retried. Submitted,
uncertain and submitting records are fenced: inspect provider results before any
separate recovery decision. Even a failed transport can need provider inspection;
a staff retry is explicit, never a refresh side effect.

Queue/scheduling storage errors produce a sticky staff-visible health warning;
raw provider/exception/database text is never stored. A scheduler error leaves
the durable queued row intact for a manual dispatch. A busy worker lock also
leaves the event queued. Fix the cause and inspect the journal; do not repeat the
application/enquiry/quote business operation to recover mail. The sticky warning
requires operator investigation, not an automatic green reset. If the database
cannot persist even a warning, the staff journal's database-error handling remains
the fallback; no claim of complete mail journaling is made during storage outage.

Capture follows verified source reads/writes. Canonical application reads,
enquiry views/retries and staff quote reads reconcile a committed source whose
initial event capture was interrupted. No event is sent from an unverified source
write. Reconciliation can recover only application revisions still present in
the canonical application record; replaced intermediate application decisions
are intentionally superseded, not reconstructed from guesses. It is not an
automatic historical/bulk backfill. Mail errors never roll back or recreate
business records, orders or stock. Retail notifier classes, mail filters and
receipt templates are untouched.

## Validation and remaining gates

Run the relevant theme build with its existing reference integrity gates. The
focused offline notification harness exercises actual application/enquiry/quote
mutation methods, stable event identity, disable/activation gates, source/access
checks, private localized links, duplicate Send/retry handling, concurrent worker
fencing and transport/storage failure states. It stubs transport and WordPress
storage; it does not prove a live provider, DNS or inbox outcome.

Owner acceptance is the standing WholeSale **workflow** acceptance after an
independent PASS; it does not claim manual UI inspection. Desktop/mobile visual
inspection remains with the owner. Real recipient/sender approval, target SMTP,
controlled delivery evidence and enablement remain explicit release gates. W13
can complete as reviewed disabled implementation because the live card requires
those checks **before live enablement**, not permission to enable mail now.
