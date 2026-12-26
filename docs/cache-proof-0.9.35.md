# Cache proof normalization (0.9.35 local candidate)

Proof protocol 2 distinguishes DOM-decoded text from source serialization. Block formatting whitespace can change during HTML minification; inline word boundaries, nested entities, non-breaking spaces and preformatted text remain significant. Script/style/noscript remain outside the existing text digest. This is a textual integrity check, not a browser layout or CSS equivalence proof.

A current non-indexable snapshot may omit canonical, as WordPress legitimately does on some excluded archive pages. A canonical that is present must still be unique and match the requested URL. Indexable snapshots still require one canonical. HMAC, protocol version, resource epoch/revision/config, language, title and robots checks remain mandatory; this does not grant indexing eligibility.

Absent/duplicate markers and failed requests expose bounded reason/status/current-or-historical/root-relative paths only. No query string, foreign destination, body, credential or raw SQL is recorded. Old protocol proofs fail closed until the existing URL cache maintenance obtains a new render. Product versioned internal cache keys keep old payloads separate without changing content fingerprints or globally clearing cache.

A read-only public cache probe cannot store incomplete translated HTML in the internal page cache. An ordinary subsequent visitor must retain the opportunity to discover visible missing text through the existing parser/translator. Complete read-only renders can still be cached.

No schema, new queue, source/TM migration, forced indexing, provider call or production operation is introduced. Roll back the whole product package including its pinned Core; existing source/TM changes and cache outbox effects are not atomically rolled back by a code downgrade.
