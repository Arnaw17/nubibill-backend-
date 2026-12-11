# Phase C7.2 — Repository-Wide Residual Credential Audit Report

**Date:** 2026-12-07  
**Project:** `C:\Nubibill Laravel`  
**Scope:** Local development repository inspection and remediation only (remote hosting/cloud infrastructure excluded; `.env` unmodified; Git history not rewritten; zero plaintext secrets or full hashes included in this report).  
**Final Verdict:** **PASS** *(Zero active production/runtime hardcoded credentials or embedded `APP_KEY` values remain across all `456` scanned application, seeder, migration, config, route, view, public, CI, and container build files; intentional test-only fixtures, documentation examples, and manual CLI tooling remain strictly isolated or classified below.)*

---

## 1. Scan Scope & Inspected Locations

Inspected all tracked and workspace files in `C:\Nubibill Laravel` (excluding `.git/`, `vendor/`, `node_modules/`, binary assets, `storage/`, and live `.env` / `.env.backup` files):
- `app/` (Controllers, Services, Models, Console Commands, Middleware, Requests)
- `bootstrap/`, `config/`, `routes/`, `resources/`, `public/`
- `database/seeders/`, `database/factories/`, `database/migrations/`
- `tests/` (Unit & Feature test suites)
- Container/CI/deploy/config templates (`Dockerfile`, `docker-entrypoint.sh`, `render.yaml`, `.github/workflows/deploy.yml`, `.env.example`, `.env.production.example`, `.env.testing`, `phpunit.xml`)
- Root helper scripts and `scratch/` / `deploy/` / `docs/` / Markdown reports

---

## 2. Findings Classification & Remediations

| Finding Location | Observed Pattern | Classification | Action Taken |
| --- | --- | --- | --- |
| [`Dockerfile`](file:///C:/Nubibill%20Laravel/Dockerfile#L48-L60) (line 53) | Embedded retired static `APP_KEY` (`SHA256_8=5cfab672`) inside `ENV` instruction | **Historical / Obsolete Secret Risk in Build Config** | **Removed** `APP_KEY="..."` line from `Dockerfile`; runtime `APP_KEY` injection is already checked by [`docker-entrypoint.sh`](file:///C:/Nubibill%20Laravel/docker-entrypoint.sh#L5) |
| [`app/Services/MasterDataAuditService.php`](file:///C:/Nubibill%20Laravel/app/Services/MasterDataAuditService.php#L37-L38) (line 38) | Fallback string referencing the removed default admin email when `Auth::user()` is `null` | **Historical / Obsolete Reference** | **Replaced** with `$user?->email` (and `'System'` display name) so unauthenticated/CLI logs never attribute actions to a removed default admin account |
| [`app/Console/Commands/CreateSuperUserCommand.php`](file:///C:/Nubibill%20Laravel/app/Console/Commands/CreateSuperUserCommand.php) | Interactive CLI `superuser:create` command assigning `SUPER_ADMIN` using `Hash::make($password)` | **Intentional Admin CLI Tool (False Positive)** | **Preserved**; requires explicit manual CLI invocation, enforces non-empty interactive/option password for new users, and embeds zero default credentials |
| [`app/Http/Controllers/Api/V1/AuthController.php`](file:///C:/Nubibill%20Laravel/app/Http/Controllers/Api/V1/AuthController.php#L507), [`EmployeeController.php`](file:///C:/Nubibill%20Laravel/app/Http/Controllers/Api/V1/EmployeeController.php#L426) | `Hash::make($newPassword)` and `$staffUser->password = $validated['password']` | **False Positive** | **Preserved**; uses runtime validated user input, zero hardcoded values |
| [`database/seeders/DatabaseSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/DatabaseSeeder.php), [`JohnHardwareDataSeeder.php`](file:///C:/Nubibill%20Laravel/database/seeders/JohnHardwareDataSeeder.php) | Previously remediated in Phase C7.1 | **Resolved (0 hits)** | Confirmed `0` hardcoded credentials or user creation logic remain in `database/seeders/*.php` |
| [`database/factories/UserFactory.php`](file:///C:/Nubibill%20Laravel/database/factories/UserFactory.php#L31) | Default factory password hashed via `Hash::make(...)` | **Test-Only Fixture** | **Preserved**; standard Eloquent test factory never invoked in production seeding and assigns non-privileged role |
| [`tests/Feature/`](file:///C:/Nubibill%20Laravel/tests/Feature/) (`AuthRegistrationTest`, `DatabaseSeederCredentialRemovalTest`, `Stage2`–`Stage5`, `Business*Test`, etc.) | Inline synthetic passwords and test admin/superuser fixtures | **Test-Only Fixtures** | **Preserved**; run strictly against isolated `:memory:` SQLite or `nubibilling_testing` MySQL (`*_testing` enforced in `TestCase.php`) |
| [`.env.testing`](file:///C:/Nubibill%20Laravel/.env.testing#L3) (line 3) | Isolated PHPUnit-only `APP_KEY` (`SHA256_8=1929ab1a`) | **Test-Only Fixture** | **Preserved**; rotated in Phase C1 to differ from both `.env` (`SHA256_8=cdb0eff4`) and retired `Dockerfile` key (`SHA256_8=5cfab672`) |
| [`scratch/run_complete_e2e_staging_audit.php`](file:///C:/Nubibill%20Laravel/scratch/run_complete_e2e_staging_audit.php#L185) | Legacy scratch verification script using temporary test user password hash inside rolled-back/test flow | **Historical / Obsolete Scratch Script** | **Preserved untouched** (not registered in routes, Artisan, or HTTP runtime) |
| [`.env.example`](file:///C:/Nubibill%20Laravel/.env.example), [`.env.production.example`](file:///C:/Nubibill%20Laravel/.env.production.example), [`README.md`](file:///C:/Nubibill%20Laravel/README.md#L79), [`deploy/milesweb_deployment_guide.md`](file:///C:/Nubibill%20Laravel/deploy/milesweb_deployment_guide.md), `.agents/`, `.claude/` | Placeholder tokens (`your_db_password`, `your_cpanel_password`, `YourSecurePassword`, example docs email) | **Documentation / Example** | **Preserved**; non-functional placeholders |
| Root helper scripts (`check_*.php`, `describe_phase6_tables.php`, `list_all_tables.php`, `print_phase6_samples.php`, `build_milesweb_sql_dump.php`), [`config/backup.php`](file:///C:/Nubibill%20Laravel/config/backup.php), [`render.yaml`](file:///C:/Nubibill%20Laravel/render.yaml#L27) | `getenv('DB_PASSWORD')`, `env('BACKUP_ENCRYPTION_KEY')`, `sync: false` placeholders | **False Positives** | **Preserved**; zero hardcoded secrets present |

---

## 3. Exact Verification Commands & Exit Codes (Post-Edit)

| Check | Command | Exit Code | Result |
| --- | --- | --- | --- |
| PHP syntax validation | `php -l app/Services/MasterDataAuditService.php`, `database/seeders/DatabaseSeeder.php`, `database/seeders/JohnHardwareDataSeeder.php` | `0` | `No syntax errors detected` |
| Post-edit runtime & infra credential scan (`456` files) | PHP scanner across `app/`, `bootstrap/`, `config/`, `database/seeders/`, `database/migrations/`, `public/`, `resources/`, `routes/`, `deploy/`, `.github/`, `Dockerfile`, `docker-entrypoint.sh`, `render.yaml`, `.env*.example`, root helper scripts | `0` | **`RUNTIME_AND_INFRA_HITS=0` across `456` files** |
| Stage 2 & Stage 4 Auth Security Suites | `php artisan test tests/Feature/Stage2ApiAuthSecurityTest.php tests/Feature/Stage4SuperUserSecurityTest.php` | `0` | **8/8 PASSED, 69 assertions** |
| Seeder Credential Removal & Auth Integration (`nubibilling_testing`) | `.\vendor\bin\phpunit -c ...\phpunit.mysql.xml tests/Feature/DatabaseSeederCredentialRemovalTest.php` | `0` | **4/4 PASSED, 54 assertions** |
| Isolated CLI `php artisan db:seed` (`DB_DATABASE=nubibilling_testing`) | Verified active DB `nubibilling_testing`, then ran `php artisan db:seed` | `0` | Seeded `RoleAndPermissionSeeder` + `ReturnReasonSeeder` cleanly; `0` users created |
| Live `nubibilling` Admin Preservation Check | PHP Laravel DB verification against `nubibilling` | `0` | `id=01a23082-be16-73fd-8f74-b1f1d235ae34 role=SUPER_ADMIN status=ACTIVE pwd_sha8=8e45fc73 total_users=7` (unchanged) |

---

## 4. Residual Risks & Boundaries

1. **Docker Environment Requirement:** After removing the static `APP_KEY` from `Dockerfile`, any future container launch must explicitly provide `APP_KEY` (and `DB_PASSWORD`) via runtime environment configuration.
2. **Pre-C7.1 Zip Artifact:** [`deploy/nubibilling_production_release.zip`](file:///C:/Nubibill%20Laravel/deploy/nubibilling_production_release.zip) (`45.4` MB) was generated prior to Phase C7.1/C7.2; rebuild via [`deploy/build_package.ps1`](file:///C:/Nubibill%20Laravel/deploy/build_package.ps1) if a fresh release archive is ever needed locally.
3. **Retained Git History & Local Operator Secrets:** Per project safety rules, local Git history was not rewritten (`bafd925`/`625b8b1`/`7fedbcc` remain in commit history), `.env` was not altered, and [`PHASE_C7_1_SEEDER_CREDENTIAL_REMOVAL_REPORT.md`](file:///C:/Nubibill%20Laravel/PHASE_C7_1_SEEDER_CREDENTIAL_REMOVAL_REPORT.md) contains prose mentions of the previously retired test-style seeder defaults.
4. **Remote Infrastructure Excluded:** Only local files and local MySQL `8.4.9` (`nubibilling` / `nubibilling_testing`) were inspected or verified; remote Aiven/Render/MilesWeb targets referenced in historical infra files remain out of scope.
