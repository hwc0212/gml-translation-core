# First-publication resource guard — local candidate 2026-12-14

Core 0.9.34 extends the existing manual-publish option, provider lease and inventory editor. No new table, queue, provider or public-resource identity rule is introduced. Global AI options are unchanged.

## Supported workflow

1. Save complete drafts as real WordPress posts/pages. In Manual Publishing choose “Protect saved drafts and pre-register a category before first publication”. Preview 1–10 real resource keys and optionally one category plan (taxonomy, normalized slug, plain name, HTML description), then confirm activation. Preview does not activate protection.
2. Publish through normal WordPress APIs/editor. Drafts are full-resource scopes; an included existing published page has a fixed current baseline and protects only new assets. A new category must be created with the exact reviewed values; existing terms are never adopted. Taxonomies must be public and hierarchical. WordPress permissions still apply.
3. Create current inventory with the existing inventory-only refresh. Use its existing missing-only manual editor for each title, paragraph, excerpt, SEO or image-alt asset. This feature does not store an entire article as one translation and does not publish translated siblings.
4. Finish requires current inventories and valid stored translations for all current/live or unfinished queued protected identities and all enabled local languages. French-only does not finish a four-language batch. No force release or expiry. Unused unpublished drafts/uncreated plans may cancel through the same Finish if there is no unresolved shared work. Re-prepare before publishing a cancelled draft.

## Concurrency and failure

Source hooks register native new identities before writes and hold the existing provider lease until PHP shutdown. A source request uses a 300-second lease, refreshing at subsequent guarded hooks; another provider request or Finish yields while this lease exists. This briefly serializes the source save with provider work, without disabling global AI. Existing accepted manual AI jobs and active/abandoned worker leases prevent activation; already submitted remote work is not cancelled.

Prepare/Finish use InnoDB, current reads, an option-row transaction fence and content/configuration/TM/queue CAS. Term matching also works before the created-term ID binding callback. Request-local capture prevents a render/crawl begun under protection from enqueueing old HTML after Finish. Unreadable captures and request-scope overflow also remain conservatively blocked for that request after Finish. New requests/future edits after Finish use normal AI rules.

Storage/read/limit conflicts keep protection, rather than guessing progress or releasing. A failed creation/source SQL operation can retain `started`; retry the same authorized native action and complete current inventories. No automatic rollback of published content or translation writes is provided. A scope exceeding 1000 known source identities is a blocking fault and can conservatively stop provider work; reduce scope before activation. A stuck/expired source lease uses the existing worker recovery; never delete a guard or force-unlock a live request. Hard-killed processes, unbounded requests exceeding the lease lifetime, raw SQL writes and plugins bypassing native hooks are not certified by this candidate.

## Shared data, cache and rollback

Hash identities may be shared with other pages, so protection and manual translations may affect those references. The UI does not claim its selected-resource table is an exhaustive affected-URL list. Raw source metadata is limited to existing SEO prefixes, featured-image/attachment alt and the existing crawler's post extraction; dynamic rendered fields are captured through resource-aware discovery. This is not a generic arbitrary custom-field import.

Pure activation/cancellation/Finish creates no AI task or cache purge. Normal content/inventory/manual writes retain existing readiness invalidation, internal HTML generation changes and external-cache outbox behavior. No cache freshness guarantee, forced index or reduced eligibility threshold is added. Untranslated pages retain the existing private/noindex gates.

Do not downgrade while a version-2 guard is active: an older plugin cannot interpret it safely. Prefer forward repair; finish on the candidate before a normal rollback, preserving content and TM backups. Deactivation/downgrade is not a safe AI-unblock mechanism. Source content, manual TM writes and all-language readiness are separate commits, not one atomic undo operation.

Tests are synthetic and isolated. Real AI, production caching, production editor/theme/SEO integrations and long-running lease-expiry scenarios require separate staging acceptance. Existing reported cache proof, gallery caption and mobile layout issues are outside this candidate's fix scope.
