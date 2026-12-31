# GML Translation Core

## 0.9.33 Manual request/lease handoff review (2026-12-11)

Recheck accepted explicit AI work from storage after acquiring the existing provider lease, for both manual-publication changes and worker slices. Refuse unreadable state without changing protection or queue rows, and yield a normal worker before it can complete a newly accepted explicit validation row as an ordinary cache hit. A legacy explicit request already blocked by publication protection now exits with a local reason, allowing existing ordinary work and the protected workflow to continue. Queue attempts/priority, translations, protection scope, source fingerprints and index gates remain unchanged.

No schema, new queue, new lease, provider retry or automatic release is introduced. See [the reviewed handoff contract and regression fixtures](docs/manual-publishing-review-0.9.33.txt). Product-side failure feedback keeps a bounded escaped copy of submitted human text without auto-filling a changed guard or overwriting stored translations.

## 0.9.32 Manual publishing preparation (review candidate, 2026-12-11)

Prepare an exact human translation before publishing its source while global AI stays enabled. Reuse the existing missing-only TM mutation, worker lease, manifest transaction, retry selectors and provider boundary. New preparations explicitly choose declared/new assets or full-page protection; existing scope-less local.2 preparations remain full-page. Bound shared-write review to the declared text, separate storage errors from real limits, retain observed identities and reject incomplete or concurrent finish attempts using the locking read's current value. Current-generation live references and unfinished queue tuples remain required; source-content confirmation does not change global fingerprint or index policy.

This commit retains the already tested caption/readiness prerequisites in a separate parent commit. No schema migration, automatic AI resume, forced index, new queue or production operation. Only GML Translate is to consume this Core candidate; GML SEO and LangVela remain unchanged. See [scope, safety and isolated acceptance](docs/manual-publishing-0.9.32.txt).

## 0.9.31 local candidate (2026-12-07)

Translate WooCommerce gallery data-thumb-alt through the existing scoped natural-language attribute pipeline. Keep media/control data opaque, reuse existing image-alt assets and preserve missing-source fallbacks. Add real WooCommerce and legacy source-metadata followup regressions. No schema, migration, readiness threshold, provider, cache queue or scheduling change.

## 0.9.30 local candidate (2026-12-03)

Preserve registered shortcode control syntax while retaining rendered/enclosed text. Add read-only shared-asset impact snapshots and transactional guards to the existing editor. Record bounded cache-proof difference digests and real timestamps; normalize an unassigned blog alias to the actual front page on static homes. Keep schema 3.7.0, translation keys, index gates, HMAC, leases, exact-token acknowledgement and AI pause unchanged.

## 0.9.29 Document metadata scope (local candidate, 2026-12-02)

Read cache-proof title, description, robots and canonical only from the HTML head. SVG symbol titles and foreign/body metadata cannot supply or duplicate document SEO fields. Keep the global pre-existing-proof guard, exact real-title/canonical cardinality, body digest (including SVG text), signature, snapshot, language, robots, lease and token checks. SVG markup is not rewritten. No schema, queue, retry or index-policy change. The existing no-canonical/noindex proof limitation remains.

Adds offline DOM cases and signed SVG round trips to the existing database cache-worker regression. No production deployment or GitHub update is included.

## 0.9.28 Inventory integrity diagnostics (local candidate, 2026-12-01)

Extend the existing read-only manifest lookup with explicit paged global scopes for unavailable source and verified-but-unqueued references. One aggregate query classifies unique source/target assets separately from per-resource references, Keep-source decisions and queue history. Hash-verified source fallback is unchanged. These helpers create no work, do not repair legacy NULL rows, and are called only by administrator views.

Expose diagnostic subreasons for unavailable originals, unavailable byte lengths and non-current inventory independently of the existing publication reason. Reuse the existing resource indexability result for the source-policy display. No gate, fingerprint, schema, queue, provider, cache consumer or retry policy changes. The 3.7 metadata upgrade remains additive and does not backfill old resources.

Synthetic taxonomy regression covers 36 resources and three languages, single-resource isolation, all-resource pagination, noindex preservation, shared/manual assets, Keep-source/held/history distinctions, unavailable originals and explicit failures. This is isolated acceptance, not production diagnosis or a repair of any website record.

## 0.9.27 Inventory source preservation (local candidate, 2026-11-30)

Retain verified parser source in a nullable MEDIUMTEXT column on the existing resource-string relation. Existing hashes, content fingerprints, generation rules, Translation Memory and queue ownership remain unchanged. Exact repeated scans may fill missing metadata without revoking content approval; a real metadata change still records the existing resource cache outbox and internal namespace invalidation.

Schema 3.7.0 adds the nullable column only. Upgrading a 3.6 site neither backfills all resources nor schedules a global readiness rebuild. Old rows use hash-verified existing source where available; only an explicit authoritative refresh fills the selected resource. Review, byte coverage and queue-independent inventory diagnostics share the trusted source expression. Existing current Keep-source decision length fallback is preserved; no new decision can be manufactured from an unknown hash.

A focused inventory manual entry reuses the existing missing-only TM mutation and its transaction guards. It shows shared-resource scope, refuses stale source/manifest/TM snapshots and never replaces any existing TM status. It creates neither placeholder translations nor AI jobs. Missing original text remains unavailable; it cannot be reconstructed from a hash.

Rollback hosts ignore the nullable source field and may again lack review text or partial-page byte coverage for manifest-only assets. Do not drop the column or restore a whole database to roll back code. Manifest commit and per-language readiness writes retain their existing separate transaction boundary; partial failures remain fail-closed.

## 0.9.26 Exact-URL cache request and verification (local candidate, 2026-11-27)

- Keep the resource outbox as the sole work authority. Render epochs and per-resource cursors are derived options, with no new table or AI queue.
- Wake the existing consumer after successful commit; never send network requests in a mutation transaction. The hourly recovery remains. Explicit inventory-only refresh suppresses new wakeups as before.
- Consume at most 20 adapter attempts and about 45 seconds per run under the existing 180-second lease. Rotate resources fairly; keep token-bound progress, bounded error codes and exponential retry up to one hour. After six failures, automatic attempts stop; explicit cache-only retry or a new token rearms the durable work.
- Existing boolean adapters remain supported: true means adapter_confirmed, not a proof of anonymous/private/CDN freshness.
- An extended adapter receives (url, cluster, previous_state) and returns requested (requested_at, next_due), verified (verified_at, scope), or error. Requested never acknowledges an outbox. Every configured provider and URL must finish before exact-token acknowledgement.
- Register the consuming product's adapters before its Cron early return. The product owns supported-provider detection and transport. Never treat a LiteSpeed action, boolean, HTTP 200, or purge notification alone as proof.
- Optional render filters capture the version before rendering and seal the fresh HTML before its transient write. Hits retain the original proof. Failed or changed render fences cannot be stored in the inner HTML cache. Verification checks signature, current resource/config/related-URL epochs, language, title, description, robots, canonical and visible body digest. Unknown/mutated output stays pending.
- The standalone product currently supplies a public LiteSpeed adapter. Signed dispatch and ordinary anonymous verification are separate HTTP cycles. Private variants and all CDN edges are outside this verification scope.
- Public-probe hosts may disable only the frontend's optional enqueue side effect through gml_translation_frontend_enqueue. Stored lookup, discovery, routing, SEO gates and cache rules stay unchanged. The standalone probe uses a standard identifying User-Agent, no internal crawl/cache-bypass header. Ordinary visitors retain existing enqueue behavior.
- Hosts can extend the same resource URL plan with known owned index endpoints through gml_resource_cluster_extra_urls. Existing origin, token, lease and URL-count guards remain mandatory. This does not grant ownership of third-party SEO caches.
- Shared Core source changes do not upgrade another product's vendored copy. No index-policy, source-fingerprint, TM-content or global-cache-flush change.

## 0.9.25 Explicit single-resource inventory refresh (2026-11-26)

- Add snapshot-bound inventory refresh using the existing renderer, manifest transaction and configured-language readiness calculations. Empty-target discovery still never calls the translation discover branch.
- Explicit refresh reports partial readiness failure without adding new dirty recovery hints; normal background discovery retains its existing recovery behavior.
- Detect observed cache-epoch changes during rendering/parsing and retain existing source/global/manifest version guards. This is not an atomic dependency graph for embedded products.
- Sign inventory-only source requests using the existing crawl secret. The consuming product must avoid scheduler repair in this request context and still enforce administrator capability, nonce and snapshot checks.
- Keep internal cache invalidation and resource URL outbox consistency. Cache generation can affect all GML HTML keys; registered adapters may later purge current/historical URLs. No zero-cache-side-effect or atomic multi-language rollback claim.
- No schema migration, TM mutation, AI enqueue, queue priority or publication-policy change. See [isolated acceptance and limitations](docs/inventory-refresh-0.9.25.md).

## 0.9.24 Pre-merge data boundaries (2026-11-25)

- Respect explicit null and nested JSON-LD contexts. Skip aliases, term overrides and opaque vocabularies whose schema meaning cannot be established locally.
- Share balanced code/pre/SVG boundaries between text replacement and URL rewriting, including nested and unterminated protected blocks.
- Keep existing readiness locks, snapshots, retries, TM records and publication thresholds unchanged. Consumer regressions cover the new boundaries.

## 0.9.23 Comparison text and breadcrumb labels (2026-11-25)

- Keep literal comparison signs in whole-node text reconstruction; reuse markup-start recognition in exclusion and navigation scans.
- Discover only human-readable BreadcrumbList item labels from valid schema.org JSON-LD and reuse existing scoped translation lookup, manual records and missing-string gates.
- Patch only allowlisted JSON string spans, preserving every other byte, graph identity, numbers, other schema nodes and ordinary scripts. Malformed, duplicate-key and oversized payloads are untouched.
- Localize breadcrumb item page URLs through existing public-navigation rules, preserving installation boundaries, pagination, fragments, media and service exclusions. No competing schema or SEO ownership change.
- No schema/TM migration, forced index, new queue, AI transport, scheduler or data rewrite. Source and translated page discovery may include previously unseen breadcrumb labels.

## 0.9.22 Excluded text reconstruction (2026-11-23)

- Preserve visible text and title contents inside existing notranslate, translate=no and configured simple-selector exclusions, including when the same source text is translated outside the excluded region.
- Reuse the existing markup scanner and ancestor stack. Preserve exact excluded bytes, raw textarea/code/SVG protection and allowed attribute handling.
- Match the HTML translate=no value case-insensitively. No Translation Memory, queue, readiness or schema migration.
- Share balanced SVG boundaries with the output buffer and apply HTML quote rules after literal backslashes, preserving technical anchors while localizing following public navigation.
- Consumer regressions cover exact parser output and the real WordPress/TM/output-buffer path.

## 0.9.21 Readiness measurement visibility (2026-11-23)

- Expose the existing unknown source-length count as a nullable read-only policy result so hosts can distinguish incomplete measurement from 100% of recorded bytes.
- Keep all index-readiness conditions, thresholds, source/translation version checks, scheduling and recovery behavior unchanged.
- Cover measured, unmeasured and unknown-length policy results without changing publication decisions.

## 0.9.20 Translation snapshot consistency (2026-11-19)

- Calculate TM fingerprints and readiness counts inside the per-language transaction after locking its current manifest and readiness row.
- Preserve real TM deletion, operator hold, missing-only insert and human-edit outcomes while readiness work is running.
- Carry each discovery attempt's starting or committed tuple through its write path so a post-error read cannot bind an old cooldown to a newer source.
- Retain exponential backoff for unchanged failures, including state-write rollbacks.
- Drive TM invalidation from materialized hash-related resources and lock M -> R -> S, avoiding language-wide secondary-index lock inversions.
- Add deterministic interleavings and real two-process deletion races for existing/missing readiness rows under REPEATABLE READ and READ COMMITTED.

## 0.9.19 Readiness and retry callback fencing (2026-11-19)

- Fence each language readiness write against its manifest snapshot under a row lock.
- Bind readiness-failure invalidation to the committed source snapshot and propagate superseded-work errors.
- Bind retry cooldowns to source snapshots so a late failed worker cannot restore an obsolete delay after an edit.

## 0.9.18 Review corrections (2026-11-19)

- Preserve newer completed manifests when superseded source/global renders return.
- Reset inventory cooldowns after source edits and global generation changes, retaining delays for unchanged failures.
- Classify encoded installation and content paths consistently with the frontend adapter.

## 0.9.17 Navigation URL safety (review candidate, 2026-11-19)

- Preserve WordPress service endpoints, configured content/upload locations, static file links and explicit downloads during HTML navigation rewriting.
- Respect installation and origin boundaries and existing language prefixes, and preserve URL query strings and fragments through HTML attribute decoding.
- Export file/path exclusions to the product frontend adapter.

## 0.9.14 Form UI and inventory recovery (local candidate, 2026-11-17)

- Apply HTML quote rules even after literal backslashes, preserving textarea raw contents.
- Discover and rebuild textarea UI attributes and input button/reset captions; only unnamed submit captions are translatable. Preserve textarea contents, hidden/user values and named-submit business values.
- Claim dirty hints atomically before rendering; preserve new edits and failed work. Recover orphaned stale/unknown/render-error manifests from the database using the existing maintenance event. No provider work is started.
- A manifest is acknowledged only after all configured readiness rows are saved. Partial writes keep it private and retryable without changing TM.
- Persist a backfill wakeup before rendering. Retry failed resources and fence checkpoints against newer pauses/resets.
- Expose bounded inventory diagnostics and concrete readiness mismatch codes without source text, translation text, lock tokens or remote error messages.
- No schema, URL, readiness-threshold or translation-data migration. Only GML Translate consumes this candidate; GML SEO remains pinned to its existing Core.
- Added real database inventory-recovery coverage and optional native CF7 rendering test; see tests/database/form-ui-cf7.php. It requires a separately verified CF7 installation and never submits a form or sends mail.

## 0.9.13 Snapshot-safe translation deletion

- Add an optional full-row snapshot token to `GML_Translation_Memory::delete_by_id()` and recheck it under the existing translation mutation transaction before deleting.
- Require the legacy Translation Editor adapter to supply that token. A stale browser can no longer delete a newer automatic, manual, or held translation written after the row was loaded.
- Keep internal maintenance callers backward compatible while preserving the existing readiness, approval-generation, and resource-cluster invalidation contract.
- Add a real WordPress/MariaDB regression proving stale deletion is rejected, the newer tuple is preserved, and a current snapshot can delete exactly the intended tuple.

## 0.9.12 protected-token diagnostics

- Recognize fullwidth/Arabic percent signs and explicit Cyrillic length-unit/multiplication aliases without changing numbers, scale, unit meaning or dimension order. Preserve real printf types, positions, padding, width, precision and escaped percent; preserve template/URL/HTML tokens and configured protected terms.
- Bind rejected candidates to the original input identity across deduplicated and split recovery batches. Content failures remain terminal after one worker attempt; no global queue or publication-policy changes.
- Retain at most 100 private, non-autoloaded diagnostic records, each with a maximum 16,384-character candidate excerpt. Queue/source/language/context identity is checked before storage/read; credential-like values and sensitive URL parts are redacted. Only manage_options users can read diagnostics. Operational logs remain content-free; diagnostics never become TM or automatically accepted candidates.
- No schema migration. Existing failures without retained candidates cannot be retroactively diagnosed; no automatic retries or production calls. Diagnostics are bounded operational evidence, not durable translation assets.
- Synthetic tests cover deterministic failures, original batch identity, ordinary percentages, unit aliases, true printf/HTML/URL/template changes, redaction, permission and capacity bounds, escaped admin rendering, and the rc.32/rc.33 manual/held/CAS/readiness regressions.

Shared, product-neutral translation code for GML Translate and the translation
module bundled with GML SEO.

This is a build-time source package, not a WordPress plugin. End users never
install it. Each product release vendors the locked Core files into its own ZIP
and remains independently installable without Composer, npm, Git submodules, or
a third runtime plugin.

## Boundaries

Core owns translation state, storage schema, translation memory, safe AI
transport, translation prompts, bounded queue processing, manual editor logic,
bounded content crawling, translated HTML caching, parsing, glossary and
exclusion logic, language/URL utilities, and read-only translated URL
relationships.

Runtime lookups load only translation hashes used by the current page. Core
does not place an entire language dictionary into PHP or a persistent object
cache during ordinary frontend requests.

Core must not register product menus, decide which plugin owns SEO output, read
product-specific settings pages, or emit competing canonical/hreflang/sitemap
markup. Product adapters supply credentials and product state, select the SEO
authority, and expose the appropriate WordPress administration experience.

Legacy `GML_*` class names, `gml_*` options, and database tables are retained so
existing installations and rollback releases keep working.

## 0.9.11 Explicit Resource-Local Resolution

Additive schema 3.6.0 adds `gml_item_resolutions`; no Translation Memory status
or existing option/table is renamed. An administrator may keep the exact source
for one resource, language, context and current manifest snapshot. Critical
items require an additional confirmation. Decisions retain actor/time and
revocation history, use the existing worker lease and transactional snapshot
checks, and commit with durable resource-cluster invalidation. Held/rejected
content is not released by this decision.

Page policy reports genuine auto/manual coverage separately from resolved
coverage (translations plus explicitly kept source). The existing count and
length threshold remains 98%; unresolved critical items still block readiness.
Existing language URLs and navigation remain independent of AI failures.
Runtime source overrides are page-local and do not mutate shared TM. Source,
manifest or generation changes invalidate the decision. Revoke reopens it.

Rollback to 0.9.10 leaves the additive table intact but ignores its decisions.
Its raw readiness rows still count only actual translations, so kept source is
not falsely published as a completed translation. Keep a database backup and
invalidate affected rendered pages when rolling back; do not uninstall/delete
translation data as a rollback method. The explicit delete-all uninstall path
includes the new decision table; preserve-data uninstall retains it.

Real database regression `tests/database/item-resolution.php` covers decision
scope, source drift, critical confirmation, optional review, conflict/permission
checks, manual protection, held/rejected states and transactional cache failure.
The existing scheduler, Redis, root/subdirectory and format suites are retained.

## 0.9.10 Bounded Scheduler Correction

A worker processes at most eight context-correct batches in 45 seconds (less on
PHP installations with a shorter execution limit). Across internal provider
recovery, no more than eight requests, 262144 input bytes and 32768 reserved
output tokens are permitted. Requests check remaining time and the existing
pause, AI state, language scope, lease, circuit and cooldown first.

The optional `gml_translation_worker_can_request` filter lets an existing site
budget deny a call before transport. This is not a built-in daily billing ledger.
Actual provider cost and tokens can differ from conservative reservation caps.

Budget-limited work schedules one fixed-argument `gml_continue_queue` event,
five seconds ahead; recurring scheduling stays at 60 seconds. WP-Cron still
requires an external wake or visitor-triggered spawn. Registering a due event
does not promise five-second wall-clock service on an externally gated host.
No system cron configuration is modified.

Page windows last at most 900 seconds without renewal and can be preempted by
explicit priority. Small remaining counts no longer win equal-score ties.
Existing translation assets, held/manual protection and explicit retry-sample
boundaries remain unchanged.

`worker_finished` and `batch_finished` log selection stages, committed saves,
skips, failures, provider elapsed time and stop/next-due information without
source text. `scheduled_at=0` means an unknown/direct-call due time, not a
measured punctual execution. Cron callbacks capture the original due event.

Database regressions include `worker-continuation.php` and
`worker-recovery.php`. For actual local HTTP Cron, install
`tests/database/cron-fixture-mu.php` only in the disposable regression site,
run `cron-http.php prepare`, invoke local `wp-cron.php` in three windows at
least six seconds apart, then run `cron-http.php verify`. That fixture uses
100 synthetic assets, a mock provider and two batches of 20 per window.
It never belongs in a release ZIP or a production MU directory.

## 0.9.9 Percentage Validation Correction

Numeric prose percentages such as `95% or 100%` no longer become printf space-flag
arguments. Percentage values and counts are checked separately, allowing decimal
comma and whitespace localization. Real printf argument order, precision,
numbered arguments, escaped percent, links, placeholders and dimensions remain
protected. Numeric-percent context followed by whitespace/punctuation is treated
as prose; adjacent directives such as `5%s` remain format arguments.

Protected-token errors record the kind, source/target token counts and the first
mismatch position, not source text, candidate text or URL query parameters.
Existing stored failures are not rewritten or retried on upgrade. No queue,
publication, translation-memory, provider, schema or cache-policy change.

Offline format fixtures plus both Gemini/DeepSeek mock-provider paths are covered.
Production retries and real-provider quality acceptance remain separate gates.

## 0.9.8 Page Workflow Candidate

Page/resource x language, not whole-language totals, owns SEO readiness. Default
98% uses exact segment-count and source-byte coverage; missing critical title/meta,
held content, stale snapshots and explicit review rejection cannot pass by rounding.
This supersedes the 0.9.7 partial-SEO policy. Valid progressive routes remain a
product-adapter concern and need not redirect to source when below threshold.

The existing worker selects a bounded resource/language window, prioritizes manual
requests, home/direct primary navigation, configured priorities and recent demand.
Waiting age prevents permanent long-tail starvation. Explicit one-item work can
run while background work is paused; hard AI-off, unavailable credentials, provider
circuit and cooldown still apply. Existing TM receives a candidate, never an
implicit overwrite. Manual edits use transaction-bound source/TM snapshots.

Schema 3.5.0 only adds `gml_page_demand`, a daily aggregate table. Legacy tables,
option keys, assets and routes are retained. Demand is opt-in, consent-controlled
by the product adapter, rate-limited and never creates resources or calls AI.
`gml_page_demand_scores` can merge existing aggregate analytics for known IDs.
No new GSC/GA credentials or OAuth integration is introduced.

The existing cache outbox has a Cron consumer with configured exact-URL adapters.
It uses a token-bound cursor, at most 20 URLs/one resource per run, and checks the
lease after each callback. Adapters must return true only after verification and
must enforce their own request timeout (recommended <=10 seconds). Missing adapters
remain visibly unconfirmed; no global cache purge is performed.

Tests: database suite now requires 109 scenarios plus 11 exact-threshold cases;
optional `GML_TEST_REDIS_HOST` enables a real PhpRedis-backed test drop-in. Product
browser and release ZIP acceptance are separate from these database assertions.

## 0.9.7 Progressive Publication (Historical)

Machine completeness remains a diagnostic, not a universal publication threshold.
Current resource manifests with effective saved translations can publish partial
language variants, including variants with untranslated title or description.
The same authority supplies hreflang, sitemap membership and runtime SEO behavior;
the HTML buffer no longer imposes a second 100-percent-completeness veto.

Missing and quality-held segments use their original source text. Held TM is
never returned as an effective translation or overwritten by this change.
Source noindex, invalid routes, stale/unavailable manifests, zero effective
translations and explicit review policy continue to control SEO eligibility.
Products must not confuse SEO eligibility with user-facing navigation/access.
No database migration, AI request, automatic queue resume or TM write is involved.

## 0.9.6 Runtime Text Authority (Deployment Gate Open)

Request-local, language-specific upstream translation registrations are reused
without looking their target text up again as a new source. Product gettext
adapters leave formatted templates unchanged until sprintf has assembled the
exact source represented by the HTML manifest. Native locale output is not
replaced by the format-template adapter.

Visible text is rebuilt once per complete decoded text node, preserving the
original markup. Named/numeric entities share the same lookup; a translation
cannot cascade into another source replacement or replace an unrelated substring.
Stored translations, source hashes, database schema and readiness thresholds are
unchanged. The database runner includes 107 required scenarios.

This is a runtime corrective development revision, not production acceptance.
The resource-cluster contract now records maintenance work without contacting
external caches. Deployment and public acceptance remain separate gates.

### Resource-Cluster Cache Maintenance

- Readiness publication, effective TM changes, quality holds and review decisions
  rotate the DB-authoritative GML HTML generation in their database transaction.
  This covers the source URL and every local alternate, not just the changed target.
- Non-autoload `gml_cache_cluster_dirty_<resource-id>` options are durable unique
  invalidation tokens. Indexed, set-based inserts retain high-fanout work without
  a request-side loop over all pages. No new schema or queue resume is required.
- `gml_cache_cluster_urls_<resource-id>` retains exact local cluster URLs when
  resources are saved, including previous slugs and disabled local languages.
  External-domain language sites are excluded. URL history is bounded at 256;
  exceeding that bound fails the resource write instead of silently losing URLs.
- Administrators use `GML_Page_Cache::pending_clusters(20)` from a trusted local
  maintenance adapter. It returns a bounded plan with exact URLs and tokens.
  Legacy records without a URL snapshot are resolved only when their current
  source URL hash matches; unresolvable entries remain blocked and pending.
- Purge each plan's URLs at all configured external layers, then call
  `acknowledge_cluster(name, token)`. Compare-and-delete refuses acknowledgement
  after a newer change. Failed or interrupted maintenance leaves work pending.
- GML never calls a CDN, enumerates filesystem caches, or flushes Redis here.
  Nginx/Cloudflare credentials, paths, config inspection, dry-run, deletion and
  audit belong to deployment tooling, outside the product and outside webroot.
  Existing external-cache HTML is not automatically purged by a DB generation.
- Known SEO metadata hooks invalidate manifests; integrations changing eligibility
  solely through custom filters must call `invalidate_resources()` themselves.
  Avoid global cache-plugin hooks when an adapter offers only a whole-site purge.

Tests cover source-cache invalidation after DE completion, root/subdirectory URL
clusters, hold, stale Redis, rollback, exact acknowledgement and concurrent changes.
No claim of full GeneratePress/WooCommerce certification is made.

## 0.9.5 Missing-Only Recovery And Explicit Archive Discovery

`GML_Translation_Memory::insert_missing_batch($records)` is a bounded,
Core-owned recovery API. It inserts only tuples absent at write time. The
existing full unique index arbitrates concurrent writers; every existing status,
including auto, manual and pending/held, is skipped without changing its text,
status or timestamps. Existing `upsert_batch` semantics remain unchanged: do not
use that API for missing-only recovery.

Policy B applies to tuple conflicts: insert still-missing rows and return an
ordered ledger (`inserted`, `existing`, `duplicate_input`, row ID and existing
status). Conflicting duplicate inputs fail before writing. Database or
invalidation failures roll back the batch and return false. As with any database
transaction, a lost connection during COMMIT requires a fresh authoritative
read; callers must not blindly replay after an uncertain result. The API rejects
nested transactions and incompatible transactional tables or tuple indexes.
It does not replace caller authorization, source/manifest snapshot verification
or candidate quality review. It never resumes a queue or calls a provider.

Readiness generations and rendered-cache namespaces change only for inserted
tuples, not skipped records. Database generations remain authoritative with
Redis. No table/option rename or automatic data migration is introduced.

`GML_Resource_Manifest_Discovery::discover($resource, $target_language)` is an
explicit bridge from authoritative rendered resource discovery to missing-text
enqueueing, including taxonomy archives. Ordinary one-argument discovery remains
manifest-only. The optional target requires enabled local multilingual/AI
configuration, readable credentials and no circuit breaker. It may enqueue
while the worker is paused but never resumes it. Repeated discovery shares the
existing site/language enqueue lock; an all-status TM recheck protects manual
and held records even when dictionary lookup cannot serve them. Queue failures
are reported separately from a successfully saved manifest. No production
resource is automatically rescanned or requeued on upgrade.

The real database suite requires 104 scenarios, including old-behavior red
fixtures, real two-process missing-only races, error rollback, Redis and
generation preservation, explicit archive enqueueing, shared-text deduplication,
paused/AI-disabled states, root/subdirectory routing and redesign regressions.
These are synthetic-data tests, not certification of live translation quality.

## 0.9.4 Bounded Provider Output Recovery

Translation budgets now scale with source bytes, distinct item count, task
formatting overhead and target-language expansion. Short multi-item batches
start at 2048 tokens; the local per-request safety ceiling remains 8192.
These conservative local caps are not claims about a model's advertised maximum.
Known Gemini models receive documented minimal/low thinking or a zero thinking
budget; unknown models receive no guessed fields. Supported DeepSeek chat/v4
models explicitly request non-thinking mode. Saved provider/model selections
are not migrated automatically.

MAX_TOKENS/length output is never accepted. Recovery first raises the budget,
then splits batches down to single items, sharing a maximum of 12 requests,
32768 requested output tokens and 90 seconds. Network failures use queue
backoff instead of immediate transport retries. Once output recovery begins,
any later failure is terminal for the current attempt; a changed error category
cannot reset the recovery allowance. Exhausted rows are failed, not automatically
returned to pending. Failure to persist that terminal state pauses processing.

All sub-batches must validate before returning to the queue. Checks include
complete unique numbered items, protected terms, format arguments, placeholders,
links, dimensions and obvious instruction leakage. This is not a guarantee of
semantic translation quality; production samples still require human review.
Only bounded numeric provider metrics are retained in request memory. They
include failed output attempts, never credentials, source text or reasoning text.
Provider-reported completion tokens may include reasoning; missing usage is
unknown, not zero. No new database tables, options, scheduled work or frontend
API calls are introduced by this patch.

Offline regressions cover both providers, mixed-error recovery, terminal queue
persistence, format integrity and unchanged Translation Memory. The database
suite now requires 100 completed scenarios.

Provider capability references, checked 2026-09-09:
- https://ai.google.dev/gemini-api/docs/generate-content/thinking
- https://api-docs.deepseek.com/api/create-chat-completion/
- https://api-docs.deepseek.com/guides/thinking_mode/

## 0.9.3 Permanent Redirects and Narrow Quality Holds

Authoritative discovery follows at most three same-origin 301/308 redirects.
Only a final valid HTML 200 certifies a `permanent_redirect` terminal resource.
The source retains its destination and chain, but never receives the target's
manifest, translations, or public language cluster. Temporary redirects, loops,
cross-origin destinations and failed targets remain blocking errors. A failed
recheck retains the previous destination only as an exclusion hint, not proof
of a still-valid migration. A verified source 200 can restore a normal manifest.

Schema 3.4.0 adds two nullable manifest columns without renaming or removing
existing data. An incomplete schema upgrade fails closed. Known retired WP
identities retain excluded history; unresolved identities are not assumed
obsolete. Source changes revoke redirect proofs and a dirty-list overflow
schedules a new bounded inventory rather than silently losing the work.

Cache-key generation now comes from an indexed database read, so another
process cannot refill Redis with a pre-commit option value and revive old HTML.
Manifest transitions and explicit quality holds rotate the namespace within
their transaction. Unrelated cache namespaces are not flushed.

The narrow source-relative contamination guard rejects combinations of
unsupported provider/plugin names or output instructions. A single ambiguous
phrase is not a hard failure. This is not a semantic quality score or a promise
of complete hallucination detection. It never bulk-deletes Translation Memory.
`GML_Translation_Memory::hold_auto_by_id()` requires an administrator, an exact
current auto-translation snapshot, normalized identifiers and transactional
storage. It retains the original text in pending status while invalidating all
related resource snapshots. Manual translations are protected, and applying a
hold does not start paid AI work. Recovery tools must archive the old tuple and
current reverse references before invoking this mutation.

Existing tables/options and source URL formats are unchanged. Rollback requires
the previous product package and the pre-upgrade database/evidence snapshots;
an older Core does not understand the new terminal-state semantics. Historical
failure deletion remains an operator-controlled step after authoritative corpus
verification, not an automatic part of this upgrade.

## 0.9.2 Current-Page Publication Safety

Public translated routes require 100 percent coverage of the exact current
resource manifest. Historical Translation Memory remains reusable and is never
deleted, but removed hashes no longer affect readiness and only newly changed
hashes enter the queue. This prevents a redesigned page from being published
with a mixture of current source text and older translated fragments.

Exact-snapshot Human Review remains available as an optional quality workflow
through `gml_translation_review_required`. A current explicit rejection always
blocks the route, while ordinary sites do not need to approve every page and
language manually. Incomplete anonymous routes remain the responsibility of
the product adapter; GML Translate temporarily redirects them to the source and
omits them from switchers, hreflang, and multilingual sitemap clusters.

Saves to reusable builder and template records invalidate the shared manifest
generation so dependent pages are rediscovered from authoritative rendered
HTML. The save request itself remains bounded and performs no synchronous
render or provider request.

## 0.9.1 Human Review Cache Coherency

Approving or rejecting an exact translation snapshot now rotates the rendered
page-cache namespace inside the same database transaction as the current review
row and append-only audit event. The generation uses an atomic database
increment, so concurrent review or content invalidations cannot collapse into a
single stale namespace. It also advances beyond a persistent-cache value that
is ahead of the database, preventing namespace reuse after a database restore
with stale Redis or Memcached data. Anonymous routing, canonical, hreflang, and
sitemap output therefore cannot keep serving an older publication decision
after a reviewer acts.

If the cache generation cannot be updated, the review decision and its audit
event are rolled back and the existing decision remains authoritative. Database
regressions cover approval, rejection, cache-write failure, and bounded product
indexability reads.

An administrator-confirmed page-cache refresh always forces a new generation,
even if another hook already invalidated once in the same request. A failed
generation write is reported as an error instead of presenting a silent
success.

Translated HTML now combines page-local translation completeness with the same
exact resource publication decision. A backlog on unrelated resources no
longer strips hreflang or adds an incomplete-page directive to an approved
page. Version 0.9.2 keeps genuinely incomplete output closed while making
per-page Human Review an optional site policy.
Product adapters that translate WordPress gettext output before the HTML buffer
can register those target strings in a request-local, in-memory set. Rendered
readiness then counts the already translated strings without loading the full
Translation Memory, adding database queries, or weakening the exact-snapshot
publication gate.

## 0.9.0 Derived Publication Eligibility

Phase 2D adds one product-neutral, derived publication decision for every exact
resource/language snapshot. A local translated route is public eligible only
when the source resource is indexable, the route round-trips safely, machine
readiness is complete, Human Review approved the current snapshot, and that
approval still matches the current manifest and Translation Memory generation.
The result is calculated from authoritative state and is never stored as a
second `published` flag.

That mandatory-review policy describes the 0.9.0 behavior. Since 0.9.2,
machine-complete current snapshots publish by default; sites may opt back into
mandatory exact-snapshot approval, and a current rejection still blocks.

Bulk APIs load Human Review state in one joined query per 500 resources. The
manifest table now has an additive index on its existing `source_url_hash`, so
sitemap adapters can resolve source and translated URLs back to resources in
bounded reads without URL-by-language database loops. External-domain targets
remain `external_unverified` and fail closed until a future authenticated
cross-site readiness protocol exists.

Core only supplies the eligibility decision and URL cluster. Product adapters
remain responsible for SEO-plugin indexability integration and for applying the
decision consistently to routing, previews, switchers, hreflang, and sitemaps.

## Vendoring

Product repositories contain `translation-core.lock.json` plus a vendoring
tool. The lock records this package version, source commit, and SHA-256 hash for
every shipped Core file. CI verifies both the committed vendor directory and,
when checked out, this exact source commit.

## 0.8.1 Snapshot-Safe Review Hardening

The Review form now carries a bounded expected tuple containing the manifest
fingerprint/generation, global generation, translation generation, deterministic
translation snapshot fingerprint, machine state, and Human Review revision.
These values are concurrency expectations only. The decision transaction locks
and reconstructs the authoritative current database tuple and rejects every
mismatch with a dedicated conflict; it never approves whichever snapshot happens
to be current when an old form is submitted.

Concurrent decisions use first-committer-wins with an explicit stale-form
conflict. Approve/Approve, Approve/Reject, and Reject/Reject never use silent
last-writer-wins: one transaction records one current row and one append-only
audit event, while the other reviewer must refresh.

All supported Translation Memory create/update/delete paths use the Core-owned
mutation service. It invalidates durable resource readiness, advances each
affected reviewed resource/language generation once, and commits the translation
write in the same transaction. The deterministic translation fingerprint hashes
only the ordered hashes in the exact current manifest, target language, effective
translation status, and a SHA-256 digest of each effective translated value. It
therefore catches legacy/downgraded writers after readiness re-entry without
placing complete source or translation bodies in Human Review or its audit log.
Batch readiness rebuilds calculate up to 500 fingerprints per query so this
additional integrity check does not reintroduce per-resource reads.

Human Review transactions fail closed unless every participating table exists
and uses InnoDB. Transaction start, current-decision write, audit insert, and
commit results are all checked. Existing non-transactional tables are reported
as an actionable health error and are never converted automatically.

Machine and Human states remain separate:

| Machine snapshot | Stored decision | Snapshot match | Effective Human Review |
| --- | --- | --- | --- |
| complete | none | n/a | unreviewed |
| complete | approved | yes | approved |
| complete | rejected | yes | rejected |
| complete | approved/rejected | no | stale |
| incomplete/stale/render_error/excluded | none | n/a | blocked |
| incomplete/stale/render_error/excluded | approved/rejected | yes | blocked |
| any | approved/rejected | no | stale |
| external_unverified | none | n/a | blocked and not locally reviewable |

There is still no persisted `public_eligible` flag. In 0.9.0 the exact current
Human Review decision is one input to the derived publication eligibility API;
product adapters decide how that API affects anonymous routes and SEO output.

## 0.8.0 Human Review and Snapshot Approval

Phase 2C adds a product-neutral human-review layer above machine readiness.
Machine-complete resources remain unreviewed until an administrator explicitly
approves or rejects one exact resource/language snapshot. Decisions bind to the
manifest generation, manifest fingerprint, global generation, and translation
generation; any real source or translated-text change makes the old decision
stale. Identical authoritative rescans preserve the current decision.

The additive schema stores a cheap current decision, a translation generation,
and append-only audit events. Audit rows contain identifiers, fingerprints,
decision metadata, and notes, but never copy source or translated page text.
Translation writes, readiness invalidation, and approval-generation changes are
committed atomically, so a failed write cannot leave a new translation with an
old approval or a partial invalidation. Phase 2C does not alter routing, public
visibility, canonical output, hreflang, or sitemaps; those remain a later
publication-eligibility cutover.

The real-database suite now performs a direct MariaDB preflight before loading
WordPress, preventing a WordPress database error page with exit code zero from
being mistaken for a successful regression run.

## 0.7.2 Current-Corpus Queue and Readiness

Language progress, public language readiness, normal queue batches, limited
retries, and the safety circuit now use only unique source hashes referenced by
the current completed resource-manifest generation. Text removed or replaced
during a redesign no longer depresses current completion percentages, consumes
retry quota, or blocks a language indefinitely.

Historical queue failures, pending rows, Translation Memory, manual
translations, glossary data, and audit details are retained without migration
or deletion. The administration screens label obsolete failures as stored
history, while current missing, pending, failed, and not-yet-queued text remain
separate actionable counts.

Current-corpus filtering activates only after the full manifest inventory is
complete and free of current render errors. Before that point, public readiness
fails closed and queue controls keep the legacy scope. Public readiness requires
all critical SEO strings and 100 percent current-string coverage. This
is machine readiness, not Human Approval.

Frontend readiness uses a short-lived lightweight coverage cache and does not
scan queue history. Actionable failure counts are also cached briefly and are
invalidated with queue, Translation Memory, manifest, and backfill changes. No
database schema, URL, Provider, prompt, or uninstall policy changes are made.

## 0.7.1 Durable Readiness Invalidation

Translation Memory changes now fail closed with one indexed database update:
every current resource/language readiness row related to the changed source
hash becomes `stale` before background work begins. The readiness table itself
is the durable work ledger, replacing the single per-hash continuation option
that could be overwritten when multiple hashes had more than 500 resources.

A product-neutral worker claims at most 500 stale rows under the existing
owner-token lease, computes the batch without AI or queue changes, and persists
results in bounded multi-row writes. Claimed rows use an expiring `rebuilding`
state, so a crashed process can delay completion but cannot leave a false
`complete` result. A recurring recovery wakeup reclaims expired work after PHP,
Cron, or server interruption. Concurrent invalidation wins over an older
worker result, and overlapping hashes deduplicate through the existing unique
resource/language row.

Database schema version 3.0.1 adds only `status_id (status, id)` to the existing
readiness table. Translation Memory, queue rows, manual translations, glossary,
exclusions, routes, and public SEO output are unchanged. This remains
infrastructure-only shadow readiness; it does not approve or publish a language
variant.

## 0.7.0 Shadow Resource Readiness

Adds an additive, database-authoritative resource manifest and readiness layer
for Phase 2B shadow evaluation. Immutable resource identities connect exact
same-install, anonymous HTTP 200 HTML renders to versioned manifests, current
resource/string relations, and per-language readiness snapshots. A language is
ready only when the current manifest is complete, every critical SEO string is
translated, and at least 95 percent of all required strings are available.

Source changes stale only the affected resource. Routing or other global
changes advance one request-bounded generation and schedule bounded
rediscovery. Translation hash changes recalculate affected resources through a
reverse index without duplicating shared translation-memory rows. Backfill and
dirty discovery share the existing owner-token lease lock and support bounded,
pause/resume processing. Readiness remains available with AI disabled and is
read directly from the database; persistent object caches are never an
authority.

This release is infrastructure-only. It does not approve translations, expose
resource readiness publicly, or change routing, canonical, hreflang, sitemap,
language-switcher, or AI queue behavior.

## 0.6.2 Deferred Import Routing Refresh

Routing-affecting multilingual option changes now set one idempotent deferred
rewrite marker. Bulk imports can update several language records without
flushing per item; the next safe non-AJAX, non-Cron `init` registers the final
language rules, performs one soft refresh, and clears the marker after the
attempt. Re-importing an identical routing configuration does not schedule
another refresh.

The routing signature is limited to multilingual state, source language,
enabled target languages, and their local/external URL configuration. Display
names, flags, and ordering do not trigger rewrite work. Existing root and
subdirectory URL rules, stored translations, AI settings, queue state, and
Phase 1 atomic locks are unchanged.

## 0.6.1 Atomic Worker Locks

Queue processing, full-site crawling, and incremental discovery now share a
database compare-and-swap lease lock. Acquisition, stale takeover, renewal, and
release use owner tokens and exact stored-value comparisons, so a stale process
cannot delete or overwrite a newer owner's lock even when a persistent object
cache returns old option data. Existing queue-array and crawler-integer lock
values remain readable and are replaced atomically after they expire.

Queue recovery of rows left in `processing` is restricted to the current lease
owner. Provider calls and crawler fetches are bounded, and each worker renews
its lease before and after slow work and before committing shared progress. A
worker that outlives its lease stops writing; its shutdown handler can release
only a lock with the same token. No table, translation row, Translation Memory
entry, URL, provider, prompt, or readiness rule changes in this release.

## 0.6.0 Uninstall Data Retention

Products can now apply an explicit, per-site uninstall preference through the
shared uninstaller. Runtime Cron events and disposable page cache are stopped
when the last GML translation host is removed. Translation memory, manual edits,
queue rows, language configuration, glossary, credentials, and settings remain
available for a later reinstall unless an administrator previously selected
complete removal.

Complete removal drops the current and legacy translation tables and deletes
translation options and transients while leaving GML SEO-owned options intact.
If another installed GML product can reuse the shared translation data, the
uninstaller does not touch shared tables, settings, cache, or jobs. Product
adapters remain responsible for their own data and for the administrator UI.

## 0.5.0 External Language Sites

A target language can now be served by an independent HTTPS website. External
languages remain available to the language provider, switcher, and hreflang
adapter, while local rewrite rules, output translation, crawling, and AI queue
selection explicitly ignore them. Missing `site_mode` values remain local, so
existing language configuration and translation data require no migration.

Same-path mapping preserves the source page path but never copies query strings
or credentials to the other domain. Homepage-only mapping is available when URL
structures differ; it is intentionally omitted from inner-page hreflang output
to avoid declaring unrelated pages as equivalents. No remote request is made.

## 0.4.11 Incremental Sync And Token Efficiency

Saving a published public post now records a bounded dirty-object marker and
schedules a two-object incremental discovery job. The job renders only changed
objects, queues missing source hashes for enabled languages, and leaves the AI
worker's pause state untouched. Provider failures or disabled AI leave markers
for a later admin/Cron retry; no provider call occurs in the editor save request.

Translation batches deduplicate identical source strings, include only protected
terms and glossary rules present in that batch, and use an output allowance sized
to the request. Pure specifications such as `<40°C`, `<70%`, and `90*45*30mm`
bypass AI and are stored unchanged. Plain-text cleanup, memory reads, attributes,
and rendered HTML preserve comparison signs while still stripping actual markup.

Standalone credential storage now includes independent encrypted Qwen and OpenAI
keys in addition to Gemini and DeepSeek. No existing key, queue row, translation,
URL, manual edit, glossary rule, or pause setting is migrated or deleted.

## 0.4.10 Failure Recovery And Readiness

Provider failures are classified without changing the queue schema. HTTP 429,
5xx, timeout and network failures return the current batch to pending without
consuming item attempts, then use a bounded automatic cooldown while the
recurring worker remains scheduled. Credential, permission, invalid-request and
missing-model failures still open the manual safety circuit. Credentials and raw
provider responses are redacted before diagnostics are stored or displayed.

Successful connection tests acknowledge existing failed rows instead of deleting
them. Administrators can distinguish later failures, review twenty recent rows,
and retry one language in samples of at most 25. Explicit retry first reconciles
rows whose translation already exists in memory, avoiding duplicate API work.

Language-level SEO readiness now tolerates a small historical tail once stored
coverage reaches 95 percent; each rendered page still requires all SEO-critical
text and 95 percent of its own visible text. New queue discoveries invalidate
readiness and rendered-page cache state. No tables, option names, translations,
URLs, pause settings or API credentials are migrated or deleted.

## 0.4.9 Gemini Responses And Cache Confirmation

The shared Gemini parser collects final text across parts, excludes thought
parts, and rejects truncated, blocked or empty output. Diagnostics contain only
allowlisted finish reasons and bounded token counts, never raw response text or
credentials. Translation and SEO adapters use the same parser. Explicit tests
have a 1024-token budget and do not retry automatically; no model is changed.

Manual page-cache refresh requires the literal REFRESH confirmation in addition
to administrator capability and nonce checks, including legacy clear actions.
Automatic content-change invalidation is unaffected. Cache commands preserve
translation storage, manual edits, queue records and all pause/safety settings.

References: https://ai.google.dev/api/generate-content and
https://ai.google.dev/gemini-api/docs/generate-content/thinking?hl=en

## 0.4.8 Independent Queue Controls

Normal pending work and approved failed-item samples have separate controls.
Start All selects every enabled normal language, while language actions affect
only their own normal scope. Paused sample IDs stay excluded from normal work.
Sample completion cannot stop explicitly started normal work. Global pause
stops both scopes; resuming one scope never implicitly resumes the other.

The optional gml_translation_normal_queue_enabled and
gml_translation_retry_sample_paused flags preserve legacy sample-only defaults
without an upgrade migration or automatic scope expansion. Explicit zero/one
values avoid WordPress treating a missing false-valued option as unchanged.
Existing tables, translations, URLs and all historical failed rows are retained.
Pause all work before rolling back files to a version without these controls.

Starts install a recurring every_minute event, replacing legacy one-off events.
The worker retains one provider batch per tick, language rotation, locking,
provider-wide circuit breaking and a maximum 25-row failure retry sample.
Content scanning no longer depends on sample state and never resumes a queue.
No new frontend scans, network requests or migrations are introduced.

## 0.4.7 Paused Sample Recovery (Historical)

An approved retry sample now has its own explicit Resume Sample command.
Pausing it no longer leaves every start control disabled. Resume validates
the existing scope (one enabled language, at most 25 IDs), credentials,
permissions, nonce, circuit breaker and active worker lock. Scheduling must
succeed before unpausing. Existing IDs, attempts, translations and unrelated
language pauses are preserved. Sample completion still pauses the queue;
neither a normal full start nor a content scan bypasses the sample boundary.

Admin-only sample summaries use a bounded primary-key lookup. No frontend
queries, provider calls, data migrations or automatic retries are introduced.
New retries use the same scheduling-first resume path. Database and local
browser tests cover repeated pause/resume, partial completion, protected
failure paths and automatic pause after completing only the approved sample.

## 0.4.6 Routing And Queue Fairness

Both adapters register language rules before the activation flush, including
activation after WordPress init. An authorized, non-AJAX/non-Cron admin request
can repair missing or outdated language rules without replacing other plugins'
persisted routes. No frontend rewrite repair, AI request or translation-data
migration is added. Multilingual routing never requires a provider credential.

Queue selection rotates after the last processed language, wrapping when no
later eligible language has work. The existing lock, one-batch limit, pause,
circuit breaker and bounded retry selection remain unchanged. Selection uses
at most two bounded queries and does not increase concurrency or reset progress.

Real WordPress regressions cover late activation, lost rules, route preservation,
language changes, disable/re-enable, root/subdirectory homepages and inner pages,
search and genuine 404s, plus Russian/Spanish fairness with a synthetic provider.

## 0.4.5 Credential Safety

Both adapters share legacy-compatible credential storage. Failed decryption
returns no key, never ciphertext. Writes must succeed and read back exactly.
The existing raw-salt AES-CBC format and option names remain unchanged for
rollback; historical Gemini/DeepSeek plaintext formats are read-only fallbacks.
Unrecognized plaintext records require re-entry, while newly saved opaque keys
are supported without a provider-prefix assumption. No keys are migrated on read.

Standalone availability checks only the selected provider's readable credential.
Missing or unreadable keys stop new AI work, not existing multilingual output.
Connection errors redact the actual request credential, including opaque formats.
Database tests cover save/read/test, failed writes, wrong salts, admin nonces,
permissions and preservation of the paused queue. All credentials are synthetic
and all HTTP responses are mocked; these tests do not certify a live API account.

## 0.4.4 Controls And Technical Text

Content discovery and AI work are independent. A scan can enqueue missing text
while AI is ordinarily paused, but never resumes the worker or invokes a paid
provider itself. Existing running workers keep their existing state. Credential,
multilingual, circuit-breaker and bounded-sample guards remain in force.

Shared administration controls check capabilities and nonces, schedule before
resuming AI, and expose actual batch activity rather than equating unpaused with
Running. Legacy cache commands now invalidate rendered pages only; translation
memory, manual edits and queue rows survive. Unsupported queue deletion is rejected.

Technical-safe wrapper cleanup preserves dimensions such as `90*45*30mm`,
operators and SKU symbols in provider output, visible text, titles and attributes.
This does not reconstruct already-corrupted saved translations or translate new
website content. Those require review and bounded follow-up, not a database reset.

## 0.4.3 Upgrade Safety

The 0.4.2 installer could perform an unbounded queue self-join DELETE and
dbDelta ALTER on ordinary requests. This caused a confirmed production outage.
Do not reuse that migration strategy.

0.4.3 preserves existing 2.4.0/2.5.1 tables, including historical duplicates and
manual translations. It creates only missing tables; no existing-table ALTER,
automatic deduplication, or empty-context deletion is performed. New queues
retain their unique key. A zero-wait, site/language-scoped database advisory lock
plus a recheck protects new enqueues in legacy queues without that key. If a
lock is unavailable, enqueue is skipped rather than blocking a page request.

Setup runs only on activation or permitted non-AJAX/non-Cron admin requests,
under a zero-wait per-site database lock with a two-second metadata lock timeout.
Failure does not advance the schema version, releases the lock, and has a
60-second admin retry cooldown. Existing options and translations are retained.
The schema version is a compatibility marker, not a claim that all old indexes
were rebuilt. Releases predating schema 2.4.0 need separate legacy validation.

0.4.3 tied explicit Auto-Translate start to both Cron events. 0.4.4 replaces that
behavior with independent scan and queue commands. Missing credentials, circuit
breakers, active limited samples and scheduling failures cannot be bypassed.

## Real Database Regression Tests

`tests/database` requires a disposable MariaDB 10.11 database whose name starts
with `gml_regression`, a WordPress 7.1 installation using the supplied config,
and explicit `GML_DATABASE_TESTS=1`. These tests DROP fixture tables and MUST
NOT run against a website database. They use synthetic data, not customer data.

Set `GML_TEST_WP_ROOT`, `GML_TEST_DB_HOST`, and `GML_TEST_PRODUCT_DIR`, copy
`tests/database/wp-config.php` into the disposable WordPress root, then run:

```sh
php tests/database/setup.php
bash tests/database/run.sh
```

Each product's CI runs the shared tests against its own vendored Core: fresh
activation, 130,000 legacy queue rows, 52,000 manual translations, SQL checksums,
held metadata/named locks, real permission failure/recovery, eight concurrent
enqueues and visitor bootstraps, AJAX/Cron exclusion, pause/breaker/sample/key
states, cron scheduling failure, capability and nonce rejection. API calls are
blocked. This does not replace theme/CDN/Redis and paid-provider staging tests.

First-publication resource protection (0.9.34 local candidate): see [workflow, concurrency and rollback](docs/manual-first-publication.md).

Cache proof protocol 2 and read-only cache probes (0.9.35 local candidate): see [scope and rollback](docs/cache-proof-0.9.35.md).
