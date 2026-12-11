# Phase 6.2.2 Source Review Evidence

Evidence collection date: 2026-12-10

Repository: `C:\Nubibill Laravel`

Scope: historical license lifecycle backfill correction and MySQL test harness repair.

This report is read-only evidence. It does not update `IMPLEMENTATION_STATUS.md`, modify application source, alter configuration, run migrations, or execute database cleanup.

## 1. Repository baseline and preservation evidence

Baseline status:

- Branch: `main`
- Remote tracking: `origin/main`
- Ahead: 1 existing local commit
- HEAD: `89df17e change`
- Behind: not indicated
- Working tree: dirty
- Staged changes: none indicated in `git diff --cached --stat`
- Existing tracked modifications: 56 files
- Existing untracked files: 54 at baseline

The baseline matches the working tree before the report was created. It contains numerous pre-existing Laravel modifications unrelated to the Phase 6.2.2 correction. The existing local commit remains `89df17e change`; no commit was created or altered.

Preservation result:

- Existing tracked modifications were not restored or overwritten.
- Existing untracked files were preserved.
- No file was staged or committed.
- No reset, clean, checkout, restore, migration, rollback, or database cleanup command was used.
- Flutter and SuperUser repositories were not inspected or changed in this task.

## 2. Complete source files reviewed

All listed files existed. SHA-256 values and line counts were captured for independent review.

| File | Lines | SHA-256 |
|---|---:|---|
| `database/migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php` | 124 | `E1AF2720009497026826582D6F121B3027026CBA67025C8713825FAA83F3F801` |
| `database/migrations/2026_12_10_000007_correct_historical_license_lifecycle_states.php` | 130 | `DF5CC0BB757E3E476C9077849B052204238323BDE80DEE192B65060F7D06CEA8` |
| `app/Models/BusinessLicenseToken.php` | 128 | `E69D05F952C0BC9CE153BB11A35750452C4B9D32B2AAD588342DE0F8BBEA04DC` |
| `app/Services/Subscription/SubscriptionLicenseVerifier.php` | 428 | `F88535E8E8DD34916BF2A8491F2A0EA667172B45FADE308B207213BA65834AB7` |
| `app/Services/Subscription/SubscriptionLicenseService.php` | 568 | `A9BA742A0D6ACF75A75E0E2EA80A1FAD88F1802B0AE40297538F6E7F03251B30` |
| `app/Services/Subscription/SubscriptionLedgerService.php` | 191 | `E39E665555F6C8722F0B1797EE248D2A77AEBF6CBB8255DD3C4CAAE18B719DF1` |
| `app/Http/Controllers/Api/V1/CustomerSubscriptionController.php` | 571 | `5806BCC48D27EFD9A02845D5E80F6C209F3EA2E087CD308086BE9F50780C9C1F` |
| `tests/Feature/SubscriptionDatabaseFoundationTest.php` | 697 | `551B2A89AE36B3A789E11FB66F9AAA760A43FD07E6885AEF65DC1180D1F5D3A3` |
| `tests/Feature/Phase6MySqlIntegrationAndConcurrencyTest.php` | 1225 | `89C6449A18A289C40312634A6116048FBD561DAEE45DC165E26F4D898B79A799` |
| `tests/Feature/Phase61LicenseRefreshAndPlanValidationTest.php` | 554 | `118BBB35CC20ED9C372656CAD911D11D83F2A9A58B742D01B55F30D0ABBD9702` |
| `tests/Feature/Phase62LicenseSecurityReviewTest.php` | 547 | `7B6161E7F6CF454AE9F75D37BEE28DAED168E5EFC40282E062348A9E54A7B433` |
| `tests/Feature/SubscriptionEd25519LicenseTest.php` | 641 | `01B8D817A96395BEDB668448BA70C69E119A99E08AD0D6B49FFC173640012492` |
| `tests/Feature/SubscriptionLifecycleEngineTest.php` | 609 | `274E7F41D0F08E21EC97B497F2BDDF718C0552DC7608CE620386B33DCC8A955` |

Complete source verification method: each file was read and line-count/hash inventory was captured. Key mutation methods and tests are cited below.

## 3. Lifecycle mutation-path map

### Create and issue

- `SubscriptionLicenseService::issueForBusiness()` at `app/Services/Subscription/SubscriptionLicenseService.php:78`.
- `SubscriptionLicenseService::verifyAndRefreshForBusiness()` at line 104 atomically acquires the business row lock, verifies optional proof, and refreshes or issues.
- `SubscriptionLicenseService::issueLockedForBusiness()` creates a new `BusinessLicenseToken` and supersedes prior active tokens at lines 402-434.

### Supersede

- New issuance queries active tokens for the business and sets:
  - `lifecycle_state = SUPERSEDED`
  - `superseded_by_token_id = new license ID`
  - `revoked_at = now`
  - `revocation_reason = "Superseded by token_version ..."`
- Evidence: `app/Services/Subscription/SubscriptionLicenseService.php:402-414`.

This reason remains a generated lifecycle reason, but migration 000007 does not use it as authority.

### Explicit revoke

- `SubscriptionLicenseService::revokeLicense()` at line 464 locks the business, locates the token by ID and business, and transitions it to `REVOKED`.
- It clears `superseded_by_token_id`, sets `revoked_at`, reason, and audit records at lines 500-528.
- Explicit revocation is permanent; a later superseding issuance only targets active tokens and does not overwrite `REVOKED`.

### Invalidate

- `SubscriptionLedgerService::invalidateBusinessLicensesLocked()` at line 130 targets active and superseded tokens under row locks.
- It sets `EXPIRED` for `LICENSE_INVALIDATED_ON_EXPIRY`; otherwise `INVALIDATED`.
- It does not overwrite already `REVOKED` tokens because the query excludes lifecycle state `REVOKED`.
- Evidence: `app/Services/Subscription/SubscriptionLedgerService.php:130-188`.

Call paths include:

- Switch Now: `app/Services/Subscription/SubscriptionLifecycleService.php:375-382`
- Cancellation: `SubscriptionLifecycleService.php:557-565`
- Private activation: `SubscriptionLifecycleService.php:903-910`
- Natural expiry: `SubscriptionLifecycleService.php:943-951`
- Suspension: `SubscriptionLifecycleService.php:981-989` and `1036-1043`

### Refresh and reject

- Customer endpoint `verifyAndRenewLicense()` resolves the authorized business and calls `verifyAndRefreshForBusiness()`: `app/Http/Controllers/Api/V1/CustomerSubscriptionController.php:317-347`.
- `SubscriptionLicenseVerifier::verifyOrFail()` rejects `isRevoked()` and stale versions.
- `SubscriptionLicenseVerifier::verifyForRefreshOrFail()` at line 99 permits only a presented token that is explicitly `SUPERSEDED`, remains authentic, belongs to the active subscription, and has a valid higher-version replacement.
- `resolveSupersededRefreshTarget()` at line 353 requires:
  - matching business
  - matching active subscription
  - replacement state `ACTIVE`
  - replacement `revoked_at = NULL`
  - replacement token version higher than presented token
  - replacement has not expired
  - replacement signing key is not revoked and is verifiable

## 4. Migration 000007 implementation review

Migration 000006 was left unchanged.

Migration 000007 is forward-only:

- `up()` reclassifies historical rows.
- `down()` is an intentional no-op because original lifecycle state cannot be safely reconstructed.
- It is not a reversible data migration.

Evidence hierarchy implemented:

1. Audit `LICENSE_REVOKED` => `REVOKED`.
2. Contradictory audit evidence for a token => `REVOKED`.
3. Existing explicit `REVOKED`, `INVALIDATED`, or `EXPIRED` is preserved unless contradicted by a reliable audit state.
4. Audit expiry => `EXPIRED`.
5. Audit invalidation => `INVALIDATED`.
6. Existing `SUPERSEDED` requires a matching replacement token in the same business and subscription with state `ACTIVE`, `revoked_at = NULL`, and higher token version.
7. Missing or mismatched replacement evidence => `REVOKED`.
8. No supersession evidence and non-null `revoked_at` => `REVOKED`.
9. Unrevoked row => `ACTIVE`.

Confirmed implementation details:

- It does not inspect or infer authorization from `revocation_reason`.
- It does not treat missing audits as a positive supersession condition.
- It queries replacement by ID, business, subscription, lifecycle, and null revocation.
- It verifies higher token version.
- It is repeatable: it can reprocess rows and converge to the same fail-closed result for ambiguous data.

Remaining implementation concern:

- Audit evidence is mapped only by license ID, not also business/subscription. License IDs are UUID primary keys, so cross-row collision is extremely unlikely; however, the migration does not enforce UUID uniqueness in this evidence logic. If a malformed audit references an arbitrary existing ID from another business, the result would be conservative because the ID would also need to match the row, and contradictory evidence becomes `REVOKED`.
- Severity: Low.

## 5. Historical backfill truth-table verification

| Historical evidence | Migration 000007 result | Verification |
|---|---|---|
| Unrevoked valid token | `ACTIVE` | Confirmed |
| Explicitly revoked token | `REVOKED` | Confirmed |
| Supersession-looking reason plus explicit revocation | `REVOKED` | Reason text is ignored |
| Valid replacement, same business and subscription | `SUPERSEDED` | Confirmed only for existing `SUPERSEDED` rows |
| Missing replacement | `REVOKED` | Confirmed |
| Replacement in another business | `REVOKED` | Matching business clause |
| Replacement in another subscription | `REVOKED` | Matching subscription clause |
| Invalidated token with reliable evidence | `INVALIDATED` | Confirmed |
| Expired token with reliable evidence | `EXPIRED` | Confirmed |
| Missing audit evidence | No independent authorization; explicit state or fail-closed target check governs | Confirmed |
| Contradictory evidence | `REVOKED` | Confirmed |
| Migration repeated | Idempotent for normal rows; does not corrupt or broaden supersession | Confirmed in source and SQLite regression |

One migration-safety limitation:

- `down()` cannot recover historical states. This is explicitly documented in code and is appropriate for an irreversible data-correction migration, but must be disclosed for deployment rollback plans.
- Severity: Medium.

## 6. MySQL harness implementation review

Relevant implementation:

- `createApplication()` obtains `PHASE6_MYSQL_DATABASE` or defaults to `nubibill_phase6_testing`.
- `validateTestDatabaseName()` rejects:
  - empty names
  - `nubibilling`
  - `nubibilling_testing`
  - names not ending in `_testing`
- Host is hardcoded to `127.0.0.1`.
- Setup asserts driver `mysql`, host `127.0.0.1`, selected database name, and database existence.
- Setup and teardown call tracked-record cleanup.
- Cleanup removes only `createdBusinessIds`, `createdUserIds`, `createdPlanIds`, and `createdKeyIds`.
- Gateway provider rows are preserved/restored using snapshot/restoration logic.
- No foreign-key checks are disabled.

Finding:

- The default database remains hardcoded `nubibill_phase6_testing`, but setup no longer compares against a hardcoded database name. The override is authoritative.
- Severity: Low.

Finding:

- Cleanup can remove tracked records only, but payment gateway restoration can update a shared gateway table. It deletes and reinserts `RAZORPAY` and `PAYTM` snapshots. Since the database must be a testing suffix, and the operation restores original values, it remains isolated.
- Severity: Low.

Finding:

- Cleanup is referentially ordered for child records, subscription features/limits, payments, businesses, plans, users, and keys. The suite previously failed on stale plan references, but the repaired cleanup no longer includes stale rows outside tracked test records.
- Severity: Low.

Unsafe name tests exist at `tests/Feature/Phase6MySqlIntegrationAndConcurrencyTest.php:1208-1223`.

## 7. Configuration diff review

No passwords or secret values are reproduced below.

### `.env.testing`

- Changed variable name: `APP_KEY`.
- The value is a credential-like application encryption key and was redacted.
- It does not change database connection behavior.
- Database selection remains governed by test configuration and environment variables outside this diff.

### `config/database.php`

Diff:

- `MYSQL_ATTR_SSL_VERIFY_SERVER_CERT`
- Previous MySQL and MariaDB defaults: `env('DB_SSL_VERIFY', false)`
- Current defaults: `filter_var(env('DB_SSL_VERIFY', true), FILTER_VALIDATE_BOOLEAN)`
- Both MySQL and MariaDB configurations now default to verification enabled.
- Both use the same SSL-verification expression.
- This change is unrelated to the migration correction or harness repair; it is pre-existing configuration hardening.

Severity: Low/Informational.

### `.gitignore`

Added patterns:

- `.env.local`
- `.env.*.local`
- `*.key`
- `*.p12`
- `*.pfx`

Risk:

- Appropriate protection against secrets and private certificates.
- Broad `*.key` and `*.pfx` patterns can hide legitimate source fixtures or public-key files; independent review should verify no required public key or test fixture is accidentally ignored.
- Severity: Low.

## 8. Test execution evidence

Rerun performed against SQLite for non-destructive suites:

| Suite | Command | Exit | Passed | Failed | Assertions | Skipped |
|---|---|---:|---:|---:|---:|---:|
| Phase 6.1 | `php artisan test --compact tests/Feature/Phase61LicenseRefreshAndPlanValidationTest.php` | 0 | 2 | 0 | 122 | 0 |
| Phase 6.2 | `php artisan test --compact tests/Feature/Phase62LicenseSecurityReviewTest.php` | 0 | 3 | 0 | 83 | 0 |
| Lifecycle engine | `php artisan test --compact tests/Feature/SubscriptionLifecycleEngineTest.php` | 0 | 8 | 0 | 113 | 0 |
| Database foundation | `php artisan test --compact tests/Feature/SubscriptionDatabaseFoundationTest.php` | 0 | 9 | 0 | 98 | 0 |
| API authorization | `php artisan test --compact tests/Feature/SubscriptionApiAuthorizationTest.php` | 0 | 5 | 0 | 104 | 0 |
| Enforcement middleware | `php artisan test --compact tests/Feature/SubscriptionEnforcementMiddlewareTest.php` | 0 | 3 | 0 | 57 | 0 |
| Gateway/webhook | `php artisan test --compact tests/Feature/SubscriptionGatewayAndWebhookTest.php` | 0 | 6 | 0 | 80 | 0 |

The MySQL suite was not rerun in this evidence-only task because setup/teardown executes cleanup against the isolated database. The latest earlier verified result, captured in this working session, was:

- `php artisan test --compact tests/Feature/Phase6MySqlIntegrationAndConcurrencyTest.php`
- Exit: 0
- 9 passed
- 209 assertions
- 0 failures
- 0 skipped
- Database: `nubibill_phase62_isolated_testing`

This earlier result is reported as historical evidence, not a result of the current rerun.

## 9. Concurrency coverage assessment

No actual concurrent process or thread implementation was found in the requested source files.

Sequential tests:

- `Phase61LicenseRefreshAndPlanValidationTest::test_superseded_authentic_token_refreshes_cleanly_while_revoked_and_invalid_tokens_fail_closed()` at line 190.
- `Phase62LicenseSecurityReviewTest::test_review_a_explicit_supersession_state_audit_independence_and_post_supersession_revocation()` at line 210.
- `Phase62LicenseSecurityReviewTest::test_review_b_and_e_repeated_supersession_v3_v4_v5_and_isolation()` at line 315.
- `SubscriptionLifecycleEngineTest::test_concurrency_simulation_idempotency_and_mid_transaction_rollback()` at line 452.
- `SubscriptionEd25519LicenseTest::test_idempotent_and_interleaved_concurrent_issuance_prevent_conflicting_active_licenses()` at line 414.

The lifecycle engine test named `concurrency_simulation` uses sequential calls and no process/thread overlap. It does not establish actual concurrent transaction safety.

Actual concurrent coverage:

- Not found for all seven requested scenarios.
- Remaining gap: refresh vs revocation, refresh vs key revocation, refresh vs suspension, natural expiry, Switch Now, and same superseded proof across real simultaneous processes.
- Severity: High.

## 10. Security findings and remaining risks

1. **No actual concurrency evidence — High**
   - Source: lifecycle and license tests cited above.
   - Why: row locks and transaction code are present, but overlap has not been tested.
   - Correction: add isolated OS-process or concurrent HTTP-test coverage without weakening integrity assertions.

2. **Migration 000007 rollback is no-op — Medium**
   - Source: `database/migrations/2026_12_10_000007...:125-129`.
   - Why: data-state corrections cannot be reversed safely.
   - Correction: document forward-only behavior explicitly in deployment procedures.

3. **Migration 000006 remains unchanged and already-applied environments require 000007 — Medium**
   - Source: migration 000006 lines 60-75 and migration 000007.
   - Why: 000006 alone preserves the prior heuristic defect.
   - Correction: deploy 000007 before declaring historical data corrected.

4. **Migration audit evidence is stateful but no audit absence authorization is used — Low**
   - Source: migration 000007 lines 77-123.
   - Why: missing audit evidence only removes supersession confidence and triggers target checks or fail-closed states.

5. **No server-side device binding claim — Low/Confirmed boundary**
   - Source: `BusinessLicenseToken` and verifier contain business/subscription scope, not a server `device_id`.
   - Why: device identity remains outside this migration/harness scope.

## 11. Files changed by Phase 6.2.2 versus pre-existing changes

Files changed during the Phase 6.2.2 implementation session, established from the prior implementation review:

- `database/migrations/2026_12_10_000007_correct_historical_license_lifecycle_states.php`
- `tests/Feature/SubscriptionDatabaseFoundationTest.php`
- `tests/Feature/Phase6MySqlIntegrationAndConcurrencyTest.php`

All other Laravel tracked and untracked changes are not attributable solely to Phase 6.2.2. This report did not modify application source or configuration.

## 12. Final verdict

**PARTIAL**

Confirmed:

- Migration 000006 is unchanged.
- Migration 000007 is forward-only and fail-closed.
- Existing explicit revocation cannot be turned refreshable by the supersession-looking reason heuristic.
- Supersession target matching includes business, subscription, active state, null revocation, and higher version.
- Repeated execution is source-idempotent.
- The MySQL harness no longer compares setup to a hardcoded old database name and tracks only test-created fixtures.
- Seven SQLite suites rerun successfully.

Incomplete:

- No actual concurrent process or thread coverage was found.
- The MySQL suite was not rerun during this evidence-only retrieval because its setup/teardown performs database cleanup.
- Independent deployment verification of migration 000007 on historical production-like fixtures remains recommended.

