# Phase C7.1 — Database Seeder Hardcoded Credential Removal Report

**Date:** 2026-12-07  
**Project:** `C:\Nubibill Laravel`  
**Database:** Local MySQL `8.4.9` (`nubibilling` preserved intact; `nubibilling_testing` used for isolated tests)  
**Secret Disclosure Policy:** No plaintext passwords, tokens, or full bcrypt hashes are printed; only truncated SHA-256 checksum prefixes (`pwd_sha8`) of stored hashes are used for before/after integrity checks.

---

## 1. Files Inspected & Modified

### 1.1 Files Inspected
- [`database/seeders/DatabaseSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/DatabaseSeeder.php)
- [`database/seeders/JohnHardwareDataSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/JohnHardwareDataSeeder.php)
- [`database/seeders/RoleAndPermissionSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/RoleAndPermissionSeeder.php)
- [`database/seeders/ReturnReasonSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/ReturnReasonSeeder.php)
- [`database/seeders/CategorySpecificationTemplatesSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/CategorySpecificationTemplatesSeeder.php)
- [`database/seeders/CentralProductVariantsBackfillSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/CentralProductVariantsBackfillSeeder.php)
- Repository callers/migrations/tests checked via regex scan (`app/`, `routes/`, `database/`, `config/`, `tests/`).

### 1.2 Files Modified / Created
1. **Modified [`database/seeders/DatabaseSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/DatabaseSeeder.php):**
   - Removed automatic creation of the default `ADMIN` account (`admin@nubibilling.com` / `INITIAL_ADMIN_EMAIL` / `INITIAL_ADMIN_PASSWORD` / fallback `'AdminPass123!'`).
   - Removed automatic creation of the secondary hardcoded `ADMIN` developer account (`john@example.com` / `'Secret123!'`).
   - Removed the early `return;` block that previously aborted downstream master-data seeding in production when `INITIAL_ADMIN_PASSWORD` was unset.
   - Removed demo store business/outlet creation (`BUS-BFMC378UAMES`, `John Hardware Store`) and the call to `JohnHardwareDataSeeder::class`.
   - Switched `app_config` (`id = 'system'`) seeding from `updateOrInsert()` to non-destructive `insertOrIgnore()` so operator maintenance/config changes are never overwritten.
   - Preserved `RoleAndPermissionSeeder::class` (guarded by `Schema::hasTable('permissions') && Schema::hasTable('roles')`) and added `ReturnReasonSeeder::class` (guarded by `Schema::hasTable('return_reasons')`).
2. **Modified [`database/seeders/JohnHardwareDataSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/JohnHardwareDataSeeder.php#L709-L720):**
   - Removed `User::firstOrNew(...)` account creation and hardcoded `'Password123!'` password assignment for sample employees (`arnaw@gmail.com`, `aditya@gmail.com`), replacing it with a read-only `User::where('email', $email)->value('id')` lookup that never creates users or resets passwords even if invoked directly.
3. **Created [`tests/Feature/DatabaseSeederCredentialRemovalTest.php`](file:///C:/Nubibill%20Laravel/tests/Feature/DatabaseSeederCredentialRemovalTest.php):**
   - Isolated MySQL (`nubibilling_testing`) regression test covering seeder user-creation absence, double-run idempotency, existing superadmin/admin hash preservation, old-credential login rejection, existing superadmin auth continuity, direct `JohnHardwareDataSeeder` safety, and normal user registration continuity.

---

## 2. Master-Data Seeders & Configuration Preserved

- [`RoleAndPermissionSeeder`](file:///C:/Nubibill%20Laravel/database/seeders/RoleAndPermissionSeeder.php): preserved intact (`81` permissions and `10` system RBAC roles via idempotent `updateOrInsert`).
- [`ReturnReasonSeeder`](file:///C:/Nubibill%20Laravel/database/seeders/ReturnReasonSeeder.php): preserved intact (`6` system return reasons via `ReturnReason::firstOrCreate`).
- [`CategorySpecificationTemplatesSeeder`](file:///C:/Nubibill%20Laravel/database/seeders/CategorySpecificationTemplatesSeeder.php) & [`CentralProductVariantsBackfillSeeder`](file:///C:/Nubibill%20Laravel/database/seeders/CentralProductVariantsBackfillSeeder.php): inspected (`0` credential/user logic) and preserved untouched.
- System `app_config/system`, `business_types`, `business_sub_types`, `product_categories`, `units`, normal `/api/v1/auth/register`, and `/api/v1/auth/login`: preserved intact.

---

## 3. Exact Test Commands & Exit Codes

| Check | Command | Exit Code | Result |
| --- | --- | --- | --- |
| PHP syntax lint | `php -l` on `DatabaseSeeder.php`, `JohnHardwareDataSeeder.php`, `RoleAndPermissionSeeder.php`, `ReturnReasonSeeder.php`, `DatabaseSeederCredentialRemovalTest.php` | `0` | `No syntax errors detected` |
| Static credential scan (`database/seeders/*.php`) | PowerShell `Select-String` (`AdminPass123`, `Secret123`, `Password123`, `INITIAL_ADMIN`, `admin@nubibilling`, `john@example`, `Hash::make`) | `0` | `SEEDER_CREDENTIAL_HITS=0` |
| Isolated PHPUnit feature suite (MySQL `nubibilling_testing`) | `.\vendor\bin\phpunit -c ...\phpunit.mysql.xml tests/Feature/DatabaseSeederCredentialRemovalTest.php` | `0` | **4/4 PASSED, 54 assertions** (`133,973 ms`) |
| Isolated CLI `php artisan db:seed` x2 (`DB_DATABASE=nubibilling_testing`) | Verified `TARGET_CLI_DB=nubibilling_testing`, seeded preserved `SUPER_ADMIN` (`sha8=545d0197`), ran `php artisan db:seed` twice | `0` (`run 1`) / `0` (`run 2`) | `users=1`, `sha8=545d0197` unchanged, `app_config=1`, `roles=10`, `permissions=81`, `return_reasons=6` (no duplicates, no auto-created admins) |
| Stage 2 Auth Security Regression | `php artisan test tests/Feature/Stage2ApiAuthSecurityTest.php` | `0` | **4/4 PASSED, 39 assertions** |

---

## 4. Before / After Administrator Record Verification

### 4.1 Live `nubibilling` Database (Preserved Untouched)

| User ID | Email | Role | Status | Before `pwd_sha8` & `updated_at` | After `pwd_sha8` & `updated_at` |
| --- | --- | --- | --- | --- | --- |
| `01a23082-be16-73fd-8f74-b1f1d235ae34` | `superadmin@nubibilling.com` | `SUPER_ADMIN` | `ACTIVE` | `8e45fc73` (`2026-12-01 13:00:04`) | `8e45fc73` (`2026-12-01 13:00:04`) |
| `9d5a8c00-c4c0-4b32-a379-6b2664ca1ddf` | `c1_auth_verify_0b7810f7@local.test` | `SUPER_USER` | `ACTIVE` | `875e525f` (`2026-12-07 19:06:21`) | `875e525f` (`2026-12-07 19:06:21`) |
| `f7c5d655-6093-4762-af23-42d36038b0bb` | `c1_client_verify_603e3f80@local.test` | `SUPER_USER` | `ACTIVE` | `f0f257c5` (`2026-12-07 19:09:13`) | `f0f257c5` (`2026-12-07 19:09:13`) |
| Total `users` (`7`) | All accounts preserved | — | — | `7` users (`roles=10`, `permissions=81`, `business_types=5`, `business_sub_types=6`, `product_categories=33`, `units=31`, `return_reasons=6`) | `7` users (exact match across all accounts and master tables) |

### 4.2 Isolated Test Fixture Verification (`nubibilling_testing`)
- Pre-existing `cli_preserved_sa@example.test` (`SUPER_ADMIN`, `sha8=545d0197`) remained untouched across two consecutive CLI `php artisan db:seed` executions (`users=1`, `sha8=545d0197`).
- In `DatabaseSeederCredentialRemovalTest`, pre-existing `preserved-superadmin@example.test` (`SUPER_ADMIN`) and `preserved-admin@example.test` (`ADMIN`) retained identical bcrypt hashes across two `db:seed` runs, authenticated cleanly (`POST /api/v1/auth/login` -> `200`, `GET /api/v1/auth/me` -> `200`), and rejected removed seeder credentials (`admin@nubibilling.com` / `AdminPass123!`, `john@example.com` / `Secret123!`) with `401`.
- `.env` and `.env.testing` credentials were not modified, Git was not reset, and all pre-existing working-tree changes remain intact.
