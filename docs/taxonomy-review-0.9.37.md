# Taxonomy pre-merge review — Core 0.9.37

2026-12-19 local candidate, based on Core 0.9.36 / Translate local.7. No schema or source hash change.

A real post-write prospective-parent SELECT fault can occur after a category move commits. Old ancestors/descendants had been fenced, but the new ancestor had not: its direct post count and revision could stay unchanged, so bounded recovery kept its old complete/public inventory. A failed WordPress ancestry lookup could also yield a partial URL. The candidate fences prospective ancestors before source SQL, validates the entire ancestry before get_term_link, and retains the existing dirty key on post-write lookup failure. Other descendants of the prospective parent are not invalidated.

Dependency lookup and source identity resolution can fail before discover returns its attempted tuple. An empty tuple then resets retries at every pass. The candidate captures the existing manifest tuple before the attempt and prefers discovery's actual written tuple when available. A later row is never adopted as the owner of an earlier failure. Stable failures back off; an overlapping or later source change starts a fresh retry.

Eight new database cases extend taxonomy-sync.php: persistent dependency API/SQL failure, source-identity SQL failure, lookup/edit interleaving, post-write prospective-parent fault, pre-write parent fault, source UPDATE failure, and one-language readiness failure. Existing hierarchy and route tests additionally check grandchild synchronization and unrelated prospective-parent siblings. All use synthetic sources, the existing native manual guard, four enabled languages, and blocked real provider transport. Initial fault-injection cache misses and source overlays are recorded separately from installed-ZIP acceptance.

The local.7 package and existing PR CI are frozen baseline evidence. Final local.8 results belong to its own installed ZIP, not to the current GitHub heads. No push, merge, release, deployment, production inventory refresh or production protection release is implied.

Existing shared internal cache-generation and resource outbox side effects remain. No all-language/source/cache atomic rollback guarantee is added. A continuous database outage, third-party direct SQL, custom rendered dependencies, long source operations beyond leases and all persistent-cache timing combinations are not established by these tests. Preserve manual translations and source noindex; do not force Finish/index or lower thresholds to mask failures.
