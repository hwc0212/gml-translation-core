#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
: "${GML_TEST_PRODUCT_DIR:?Product checkout required}"
: "${GML_TEST_WP_ROOT:?Disposable WordPress installation required}"
test "${GML_DATABASE_TESTS:-}" = 1

scenario_count=0
expected_scenarios=111
run_scenario() {
    local output
    if ! output="$("$@" 2>&1)"; then
        printf '%s\n' "$output" >&2
        return 1
    fi
    printf '%s\n' "$output"
    if ! grep -Fq 'MARKER wordpress_bootstrap_loaded' <<<"$output"; then
        echo "Database scenario exited without the WordPress bootstrap marker: $*" >&2
        return 1
    fi
    scenario_count=$((scenario_count + 1))
    GML_LAST_SCENARIO_OUTPUT="$output"
}

php "$ROOT/preflight.php"
php "$ROOT/../test-format-quality.php"
php "$ROOT/../test-cache-proof-fields.php"
php "$ROOT/../test-cache-proof-normalization.php"
php "$ROOT/../test-cache-proof-inspection.php"
php "$ROOT/empty-database-preflight.php"
run_scenario php "$ROOT/upgrade.php"
run_scenario php "$ROOT/request-context.php" ajax
run_scenario php "$ROOT/request-context.php" cron
run_scenario php "$ROOT/scan-context.php"
run_scenario php "$ROOT/enqueue.php" prepare
pids=()
for i in {1..8}; do
    php "$ROOT/enqueue.php" worker &
    pids+=("$!")
done
for pid in "${pids[@]}"; do wait "$pid"; done
run_scenario php "$ROOT/enqueue.php" verify
run_scenario php "$ROOT/controls.php"
export GML_TEST_CORE_SRC="$(cd "$ROOT/../../src" && pwd)"
run_scenario php "$ROOT/locking.php"
unset GML_TEST_CORE_SRC
run_scenario php "$ROOT/cache-confirmation.php"
run_scenario php "$ROOT/cache-generation-race.php"
run_scenario php "$ROOT/css-registration.php"
run_scenario php "$ROOT/cache-response-boundary.php"
expected_scenarios=$((expected_scenarios + 1))
run_scenario php "$ROOT/dictionary-failure.php"
run_scenario php "$ROOT/gemini-response.php"
run_scenario php "$ROOT/failure-recovery.php"
run_scenario php "$ROOT/seo-connection.php"
run_scenario php "$ROOT/sample-resume.php"
run_scenario php "$ROOT/sample-schedule.php"
run_scenario php "$ROOT/queue-scopes.php"
run_scenario php "$ROOT/technical-text.php"
run_scenario php "$ROOT/runtime-authority.php"
run_scenario php "$ROOT/translation-quality.php"
run_scenario php "$ROOT/protected-diagnostics.php"
run_scenario php "$ROOT/technical-queue.php"
run_scenario php "$ROOT/token-efficiency.php"
run_scenario php "$ROOT/provider-budget.php"
run_scenario php "$ROOT/queue-budget.php"
expected_scenarios=$((expected_scenarios + 1))
run_scenario php "$ROOT/worker-integrity.php"
expected_scenarios=$((expected_scenarios + 1))
run_scenario php "$ROOT/legacy-retry.php"
expected_scenarios=$((expected_scenarios + 1))
run_scenario php "$ROOT/explicit-integrity.php"
expected_scenarios=$((expected_scenarios + 1))
run_scenario php "$ROOT/retry-concurrency.php"
expected_scenarios=$((expected_scenarios + 1))
run_scenario php "$ROOT/dispatch-boundaries.php"
run_scenario php "$ROOT/memory-missing-only.php"
run_scenario php "$ROOT/manifest-queue-gap.php"
run_scenario php "$ROOT/memory-missing-concurrency.php" prepare
memory_one_log="$(mktemp)"
memory_two_log="$(mktemp)"
php "$ROOT/memory-missing-concurrency.php" worker one >"$memory_one_log" 2>&1 & memory_one_pid=$!
php "$ROOT/memory-missing-concurrency.php" worker two >"$memory_two_log" 2>&1 & memory_two_pid=$!
wait "$memory_one_pid"
wait "$memory_two_pid"
cat "$memory_one_log" "$memory_two_log"
grep -Fq 'MARKER wordpress_bootstrap_loaded' "$memory_one_log"
grep -Fq 'MARKER wordpress_bootstrap_loaded' "$memory_two_log"
rm -f "$memory_one_log" "$memory_two_log"
run_scenario php "$ROOT/memory-missing-concurrency.php" verify
run_scenario php "$ROOT/credentials.php"
run_scenario php "$ROOT/credentials-admin.php"
run_scenario php "$ROOT/provider-adapters.php"
run_scenario php "$ROOT/external-language-sites.php"
run_scenario php "$ROOT/queue-fairness.php"
for scenario in resume breaker sample schedule queue-schedule no-key unauthorized nonce; do
    run_scenario php "$ROOT/crawl.php" "$scenario"
done
run_scenario php "$ROOT/incremental-sync.php"
run_scenario php "$ROOT/inventory-recovery.php"
expected_scenarios=$((expected_scenarios + 1))
for isolation in repeatable committed; do
    for readiness_case in existing missing; do
        run_scenario php "$ROOT/readiness-tm-concurrency.php" prepare "$readiness_case" "$isolation"
        reader_log="$(mktemp)"
        writer_log="$(mktemp)"
        php "$ROOT/readiness-tm-concurrency.php" reader "$readiness_case" "$isolation" >"$reader_log" 2>&1 & reader_pid=$!
        php "$ROOT/readiness-tm-concurrency.php" writer "$readiness_case" "$isolation" >"$writer_log" 2>&1 & writer_pid=$!
        wait "$reader_pid"
        wait "$writer_pid"
        cat "$reader_log" "$writer_log"
        grep -Fq 'MARKER wordpress_bootstrap_loaded' "$reader_log"
        grep -Fq 'MARKER wordpress_bootstrap_loaded' "$writer_log"
        rm -f "$reader_log" "$writer_log"
        run_scenario php "$ROOT/readiness-tm-concurrency.php" verify "$readiness_case" "$isolation"
        expected_scenarios=$((expected_scenarios + 2))
    done
done

slug="$(basename "$GML_TEST_PRODUCT_DIR")"
test "$slug" = gml-seo || test "$slug" = gml-translate
test -f "$GML_TEST_WP_ROOT/wp-config.php"
if [ ! -e "$GML_TEST_WP_ROOT/wp-content/plugins/$slug" ]; then
    ln -s "$GML_TEST_PRODUCT_DIR" "$GML_TEST_WP_ROOT/wp-content/plugins/$slug"
fi
run_scenario php "$ROOT/lifecycle.php" activate
if ! grep -Fq 'MARKER product_activated' <<<"$GML_LAST_SCENARIO_OUTPUT"; then
    echo 'Plugin activation scenario did not prove the product became active.' >&2
    exit 1
fi
pids=()
for i in {1..8}; do
    php "$ROOT/lifecycle.php" frontend &
    pids+=("$!")
done
for pid in "${pids[@]}"; do wait "$pid"; done
run_scenario php "$ROOT/lifecycle.php" deactivate
run_scenario php "$ROOT/activation-conflict.php"

for home in http://gml-regression.test http://gml-regression.test/ygnaglul; do
    export GML_TEST_HOME="$home"
    run_scenario php "$ROOT/routing.php" prepare
    run_scenario php "$ROOT/routing.php" request / home
    run_scenario php "$ROOT/routing.php" request /es/ home
    run_scenario php "$ROOT/routing.php" request '/es/?utm_source=test' home
    run_scenario php "$ROOT/routing.php" request /de/routing-about/ page
    run_scenario php "$ROOT/routing.php" request /es/missing-fixture/ missing
    run_scenario php "$ROOT/routing.php" request /xx/ missing
    run_scenario php "$ROOT/routing.php" request '/es/?s=test' search
    run_scenario php "$ROOT/routing.php" break-rules
    run_scenario php "$ROOT/routing.php" repair
    run_scenario php "$ROOT/routing.php" request /de/ home
    run_scenario php "$ROOT/routing.php" import
    run_scenario php "$ROOT/routing.php" request /fr/ home
    run_scenario php "$ROOT/routing.php" request /it/ home
    run_scenario php "$ROOT/resource-readiness.php"
    run_scenario php "$ROOT/readiness-durable.php"
    run_scenario php "$ROOT/resource-cluster-cache.php"
    run_scenario php "$ROOT/current-corpus-readiness.php"
    run_scenario php "$ROOT/permanent-redirect.php"
    run_scenario php "$ROOT/redesign-sync.php"
    run_scenario php "$ROOT/resource-approval.php"
    run_scenario php "$ROOT/resource-approval-hardening.php"
    run_scenario php "$ROOT/resource-approval-invalidation.php"
    run_scenario php "$ROOT/public-eligibility.php"
    for concurrent_case in approve_approve approve_reject reject_reject; do
        case "$concurrent_case" in
            approve_approve) decision_one=approve; decision_two=approve ;;
            approve_reject) decision_one=approve; decision_two=reject ;;
            reject_reject) decision_one=reject; decision_two=reject ;;
        esac
        run_scenario php "$ROOT/resource-approval-concurrency.php" prepare "$concurrent_case"
        worker_one_log="$(mktemp)"
        worker_two_log="$(mktemp)"
        php "$ROOT/resource-approval-concurrency.php" worker "$concurrent_case" one "$decision_one" >"$worker_one_log" 2>&1 & worker_one_pid=$!
        php "$ROOT/resource-approval-concurrency.php" worker "$concurrent_case" two "$decision_two" >"$worker_two_log" 2>&1 & worker_two_pid=$!
        wait "$worker_one_pid"
        wait "$worker_two_pid"
        cat "$worker_one_log" "$worker_two_log"
        grep -Fq 'MARKER wordpress_bootstrap_loaded' "$worker_one_log"
        grep -Fq 'MARKER wordpress_bootstrap_loaded' "$worker_two_log"
        rm -f "$worker_one_log" "$worker_two_log"
        run_scenario php "$ROOT/resource-approval-concurrency.php" verify "$concurrent_case"
    done
    run_scenario php "$ROOT/routing.php" cleanup
done

run_scenario php "$ROOT/page-workflow.php"
php "$ROOT/../test-page-readiness-policy.php"
expected_scenarios=$((expected_scenarios + 1))
run_scenario php "$ROOT/page-scheduling-cache.php"
run_scenario php "$ROOT/inventory-cache-effects.php"
run_scenario php "$ROOT/cache-worker-verification.php"
run_scenario php "$ROOT/shortcode-controls.php"
run_scenario php "$ROOT/reliability-editing.php"
run_scenario php "$ROOT/editor-impact-ajax.php"
expected_scenarios=$((expected_scenarios + 3))
run_scenario php "$ROOT/manifest-source.php"
run_scenario php "$ROOT/legacy-source-followup.php"
expected_scenarios=$((expected_scenarios + 1))
if [ -f "$GML_TEST_WP_ROOT/wp-content/plugins/woocommerce/woocommerce.php" ] && [ -f "$GML_TEST_PRODUCT_DIR/tests/fixtures/wc-gallery-alt-translations.json" ]; then
    run_scenario php "$ROOT/wc-thumbnail-alt.php"
    expected_scenarios=$((expected_scenarios + 1))
fi
expected_scenarios=$((expected_scenarios + 1))
expected_scenarios=$((expected_scenarios + 2))
expected_scenarios=$((expected_scenarios + 2))
run_scenario php "$ROOT/worker-continuation.php"
run_scenario php "$ROOT/worker-recovery.php"
expected_scenarios=$((expected_scenarios + 1))
run_scenario php "$ROOT/item-resolution.php"
run_scenario php "$ROOT/inventory-integrity.php"
expected_scenarios=$((expected_scenarios + 1))
# Manual-publish tests exercise the native Translate admin adapter as well as Core.
if [ -f "$GML_TEST_PRODUCT_DIR/gml-translate.php" ]; then
    expected_scenarios=$((expected_scenarios + 1))
    run_scenario php "$ROOT/cache-proof-capture.php"
    export GML_MANUAL_TEST_BARRIERS="$(mktemp -d)"
    run_scenario php "$ROOT/manual-publish/batches.php"
    expected_scenarios=$((expected_scenarios + 1))
    for publication_case in cancel flow queued cas workers inflight late terms permissions fault fields limit provider-busy capture-fault; do
        run_scenario php "$ROOT/manual-publish/first-publication.php" "$publication_case"
        expected_scenarios=$((expected_scenarios + 1))
    done
    for manual_case in flow queued-retry unexpected-shared cancel conflicts-failure busy inflight concurrent-prepare admin-provider identity-effects multi-resource configuration-storage; do
        rm -f "$GML_MANUAL_TEST_BARRIERS"/*
        run_scenario php "$ROOT/manual-publish/protection.php" "$manual_case"
        expected_scenarios=$((expected_scenarios + 1))
    done
    for refinement_case in large-new large-full declared-limit read-fail old-generation growth-unused growth-declared active-read-fail cas-new-ref history-finish history-queued finish-gap durable-discovery manifest-rollback observe-concurrency finish-observe-race same-second-source late-source-cas observe-write-fail identity-limit; do
        rm -f "$GML_MANUAL_TEST_BARRIERS"/*
        run_scenario php "$ROOT/manual-publish/refinement.php" "$refinement_case"
        expected_scenarios=$((expected_scenarios + 1))
    done
    for review_case in cached-job-prepare job-between-check-and-lease cached-job-finish worker-job-between-check-and-lease worker-pending-read-error worker-pending-malformed pending-read-error pending-read-error-finish pending-malformed expired-pending legacy-pending-recovery four-language-workers four-language-fill fill-form-conflict fill-form-other-editor fill-form-escape fill-form-new-guard prepare-form-context prepare-form-other-guard; do
        rm -f "$GML_MANUAL_TEST_BARRIERS"/*
        run_scenario php "$ROOT/manual-publish/review.php" "$review_case"
        expected_scenarios=$((expected_scenarios + 1))
    done
    for redirect_case in valid valid308 chain missing-relation bad-chain source-generation target-generation stale-source stale-target wrong-destination foreign loop temporary source200 extra-hop target404 target500 wrong-language wrong-canonical wrong-robots no-proof bad-signature old-proof body-change header-robots header-repeat header-invalid header-multiple header-good header-conflict noindex-target flight-target flight-source flight-relation worker-flow progress-target guard-target guard-sql guard-commit guard-lease guard-blocker manual-preserved; do
        run_scenario php "$ROOT/cross-resource-cache-redirect.php" "$redirect_case"
        expected_scenarios=$((expected_scenarios + 1))
    done
    for edit_case in stable derived other-language other-text winner aba source shared source-cache-only legacy ack malformed read-error write-error between-checks invalidation-race; do
        run_scenario php "$ROOT/manual-inventory-edit-fence.php" "$edit_case"
        expected_scenarios=$((expected_scenarios + 1))
    done
    for taxonomy_case in flow hierarchy deferred routes status lookup-fault read-fault write-fault dirty-fault after-fault recovery race-edit race-routes race-writers race-fault private fanout retry-dependency retry-dependency-sql retry-source-read-sql retry-lookup-race route-after-read-fault route-before-read-fault source-write-fault readiness-write-fault; do
        rm -f "$GML_MANUAL_TEST_BARRIERS"/*
        run_scenario php "$ROOT/taxonomy-sync.php" "$taxonomy_case"
        expected_scenarios=$((expected_scenarios + 1))
    done
    rm -r "$GML_MANUAL_TEST_BARRIERS"
    unset GML_MANUAL_TEST_BARRIERS
fi
if [ -f "$GML_TEST_PRODUCT_DIR/tests/database/uninstall.php" ]; then
    expected_scenarios=$((expected_scenarios + 1))
    run_scenario php "$GML_TEST_PRODUCT_DIR/tests/database/uninstall.php"
fi
run_scenario php "$ROOT/uninstall.php"
if [ "$scenario_count" -ne "$expected_scenarios" ]; then
    echo "Database scenario count mismatch: ran $scenario_count, expected $expected_scenarios." >&2
    exit 1
fi
echo "MARKER required_scenarios_ran=$scenario_count"
echo "OK real WordPress / MariaDB regressions for $GML_TEST_PRODUCT_DIR"
