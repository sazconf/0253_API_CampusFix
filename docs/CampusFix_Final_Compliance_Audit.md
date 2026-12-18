# CampusFix API — Final Compliance, Security & End-to-End Audit (Milestone 13)

**Project:** CampusFix — Campus Facility Complaint and Maintenance Management System (Backend REST API)  
**Repository:** `API_CampusFix` (`main` branch)  
**Authoritative Specification:** `CampusFix_SRS_0253.docx` / aligned [CAMPUSFIX_SRS_BASELINE.md](CAMPUSFIX_SRS_BASELINE.md) (v2.0)  
**Target Runtime Verified:** Windows, XAMPP Apache `2.4.71 (Win64)`, PHP `8.5.13` (`C:\xampp\php\php.exe`), MariaDB `10.11.19`  
**Final Audit Date:** December 18, 2026

---

## 1. Executive Summary & Verification Methodology

The CampusFix PHP REST API implements all backend milestones (**Milestones 1–13**) defined in [ROADMAP.md](ROADMAP.md). During Milestone 13, the backend underwent a full security audit, SRS traceability check (`FR-001`–`FR-031`, `NFR-001`–`NFR-010`), clean-database migration verification, PHP syntax lint across all 66 PHP files, and real Apache HTTP end-to-end smoke testing through `http://campusfix-api.local/api/v1`.

To report results accurately, every claim in this audit separates four evidence categories:

1. **Automated PHP CLI Integration & Unit Tests (`Application::handle` / isolated units):** Verified by `tests/Milestone2FoundationTest.php` through `tests/Milestone11NotificationsDashboardTest.php` plus `tests/Milestone13SecurityAuditTest.php`.
2. **Real XAMPP Apache HTTP End-to-End Smoke Tests (`libcurl` over TCP port 80):** Verified by `tests/Milestone13ApacheHttpSmokeTest.php` against live Apache `2.4.71` (`mod_rewrite`, `.htaccess`, `Authorization` header passthrough, `multipart/form-data` binary image upload, JSON requests, and authenticated binary image streaming) using a temporary Apache VirtualHost (`campusfix-api.local`) and `CURLOPT_RESOLVE`.
3. **Manual Source & Configuration Inspection:** Checked across `src/`, `routes/`, `config/`, `database/`, `public/.htaccess`, `.gitignore`, and `.env.example`.
4. **Outside Backend Scope / Not Executed:** Android Jetpack Compose UI screens, Android SQLite (`ComplaintDraft`, `CachedComplaintCategory`), and Android Keystore encrypted storage reside in the separate Android client repository and were not executed here. Likewise, permanent edits to host-level `C:\xampp\apache\conf\extra\httpd-vhosts.conf` and `C:\Windows\System32\drivers\etc\hosts` remain manual setup steps on each host machine.

---

## 2. Security Audit Findings & Remediations Applied

Before Milestone 13 sign-off, static inspection and adversarial testing identified five items to harden before finalization. All five were resolved in the Milestone 13 security patch (`fix: address final security audit findings`):

| Finding ID | Area | Finding Before Fix | Remediation Applied | Verification |
|---|---|---|---|---|
| **SEC-01** | Exception Disclosure | `ErrorHandler::handleException(..., $debug = true)` exposed internal server filesystem `'file'` and `'line'` keys in JSON `errors` when `APP_DEBUG=true`. | Removed `'file'` and `'line'` from API error responses in `src/Utils/ErrorHandler.php` (still logged server-side via `Logger`). | `tests/Milestone13SecurityAuditTest.php` (`PASS`) |
| **SEC-02** | HTTP Security Headers | JSON API responses did not emit `X-Content-Type-Options: nosniff` or `X-Frame-Options: DENY` by default, and binary responses lacked `X-Frame-Options: DENY`. | Added default `X-Content-Type-Options: nosniff` and `X-Frame-Options: DENY` to `Response` constructor and `Response::binary()` in `src/Utils/Response.php`. | Verified in `Milestone13SecurityAuditTest.php` and Apache HTTP responses (`PASS`) |
| **SEC-03** | Apache Dotfile Protection | `public/.htaccess` disabled directory indexing (`Options -Indexes`) and rewrote requests to `index.php`, without an explicit hidden-dotfile block rule. | Added `RewriteRule (^|/)\. - [F,L]` before the front-controller rule in `public/.htaccess`. | Verified via real Apache HTTP (`GET /.htaccess` → `403`/`404`) (`PASS`) |
| **SEC-04** | JWT Key Length Policy | `JwtService` enforced a flat 32-byte minimum secret across `HS256`, `HS384`, and `HS512`. | Enforced per-algorithm minimum secret lengths (`HS256` ≥ 32, `HS384` ≥ 48, `HS512` ≥ 64 bytes) in `src/Services/JwtService.php`. | Verified in `Milestone13SecurityAuditTest.php` (`PASS`) |
| **SEC-05 / SRS** | FR-022 Task Search | `GET /api/v1/technician/tasks` lacked optional keyword filtering (`search`/`keyword`) and wildcard escaping present on `GET /api/v1/complaints`. | Added `?string $search` (`search`/`keyword` query params) with `\`, `%`, `_` escaping in `AssignmentModel::listActiveTasksForTechnician()` and `AssignmentService::listTechnicianTasks()`, without adding Technician category filtering (per FR-022). | Verified in `Milestone13SecurityAuditTest.php` and live Apache HTTP (`PASS`) |

### Additional Verified Security Controls (Code Inspection & Tests)
- **Authentication & Sessions:** `JwtService` uses `firebase/php-jwt` (`HS256`/`HS384`/`HS512`, 900s access TTL, explicit algorithm whitelist, issuer/audience validation). Refresh tokens use `random_bytes(32)` stored only as SHA-256 hashes in `auth_tokens`, rotated inside `SELECT ... FOR UPDATE` transactions, and revoked individually on logout or globally on user deactivation/soft-delete.
- **RBAC & Mass Assignment:** `AuthMiddleware` always validates live DB `is_active = 1` and `deleted_at IS NULL` and binds canonical DB role (`auth_role`) and ID (`auth_user_id`). Services enforce disallowed-field guards (`reporter_id`, `created_by_admin_id`, `status`, `deleted_at`, `role` escalation to `ADMIN`).
- **Database Safety:** All queries use native MySQL PDO prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`, `utf8mb4`). Cross-user complaint/photo access returns `403`; cross-user notification access returns `404` to prevent resource enumeration.
- **File Upload & Image Serving:** `ImageStorage` enforces `baseDir` outside `public/`, max size `5242880` bytes (5 MB), `finfo` + `getimagesize()` image-content validation (JPEG, PNG, WebP only), random hex filenames, rollback cleanup on DB exceptions, reference-checked deletion, and authenticated binary streaming with traversal protection.

---

## 3. Real Apache HTTP End-to-End Verification

Because existing M2–M11 suites dispatch requests via `Application::handle()`, Milestone 13 verified the live **Apache `2.4.71 (Win64)` + mod_rewrite + XAMPP PHP `8.5.13` + MariaDB `10.11.19`** HTTP stack using `tests/Milestone13ApacheHttpSmokeTest.php`.

- **Apache VirtualHost Setup Tested:** Temporary Apache config binding `ServerName campusfix-api.local` to `C:/Playground/PAMfinal/API_CampusFix/public` with `AllowOverride All`, `Require all granted`, and `CURLOPT_RESOLVE campusfix-api.local:80:127.0.0.1`.
- **Verified Over Live HTTP (56/56 assertions passed):**
  - `GET /api/v1/health` (`200`), `OPTIONS` CORS preflight (`204`), security headers (`X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`), unknown route (`404`), unsupported method (`405`), hidden dotfile denial (`403`/`404`).
  - Public Reporter registration (`POST /auth/register`, `201`), multi-role login (`POST /auth/login`), refresh-token rotation & reuse rejection (`POST /auth/refresh`, `200`/`401`), and logout revocation (`POST /auth/logout`).
  - Admin user creation (`POST /users` for Technicians) and Reporter denial (`403`).
  - Authenticated category retrieval (`GET /categories` `401` unauthenticated, `200` returning 6 categories).
  - Multipart PNG upload (`POST /complaints`, `201`), Admin complaint without Reporter (`reporter_id = NULL`), cross-reporter access denial, combined `AND` filtering, Admin edit (`PATCH /complaints/{id}`).
  - Assignment & reassignment (`POST /complaints/{id}/assign`), unassigned Technician loss of access (`403`), Technician task search (`GET /technician/tasks?search=...`).
  - Multipart completion report (`POST /complaints/{id}/completion-report`), Admin rework (`POST /complaints/{id}/rework`), second completion report, `COMPLETED` & `CLOSED` transitions (`PATCH /complaints/{id}/status`), status history (`GET /complaints/{id}/history`).
  - Authenticated binary PNG streaming (`GET /complaints/{id}/photo` and `GET /completion-reports/{id}/photo`, returning raw PNG bytes) and unauthorized download rejection (`403`).
  - Notifications (`GET /notifications`, `PATCH /notifications/{id}/read`), role-scoped dashboards (`GET /dashboard` across Admin, Reporter, Technician), and cascading Admin hard delete (`DELETE /complaints/{id}`) cleaning up DB rows and uploaded PNG files.
- **Post-Run State:** All disposable test records were removed (`campusfix_db`: 0 users, 0 complaints, 0 tokens, 0 notifications, 6 categories) and `storage/uploads/` contains only `.gitkeep` placeholders.

---

## 4. Functional Requirements Compliance Matrix (`FR-001` – `FR-031`)

> Legend: **PASS** = fully implemented and verified in backend code/tests; **PARTIAL** = backend API requirement verified (`PASS`), while corresponding Android UI / client storage behavior is out of scope of this repository; **NOT APPLICABLE** = pure client-side Android SQLite requirement.

| Req ID | Requirement Summary | Status | Backend Evidence / Notes |
|---|---|---|---|
| **FR-001** | Public Reporter registration (`POST /api/v1/auth/register`) | **PASS** | `AuthService::register()`, M5 (71/71) & M13 Apache HTTP |
| **FR-002** | Multi-role user login (`POST /api/v1/auth/login`, 15m JWT + 7d refresh hash) | **PASS** | `AuthService::login()`, `AuthTokenModel`, M5 & M13 Apache HTTP |
| **FR-003** | Multiple concurrent active sessions per user | **PASS** | `AUTH_TOKENS` per-session rows verified in M5 |
| **FR-004** | Refresh token rotation (`POST /api/v1/auth/refresh`, reuse protection) | **PASS** | Transactional `FOR UPDATE` rotation in `AuthService::refresh()`, M5 & M13 Apache |
| **FR-005** | Logout (`POST /api/v1/auth/logout` + Android Keystore clear + UI placement) | **PARTIAL** | Backend `POST /auth/logout` single-session revocation **PASS** (M5 & M13 Apache); Android Keystore & Account UI live in Android app |
| **FR-006** | Revoke all active sessions on deactivation or soft delete | **PASS** | `AuthTokenModel::revokeAllForUser()` in `UserService`, verified in M6 (90/90) |
| **FR-007** | Role-based route protection via Bearer JWT & live DB state | **PASS** | `AuthMiddleware` + `RoleMiddleware` across all protected routes |
| **FR-008** | List, keyword search, filter (`REPORTER`/`TECHNICIAN`), and view user details | **PASS** | `UserController`, `UserModel`, verified in M6 (90/90) |
| **FR-009** | Admin creates `REPORTER`/`TECHNICIAN`; rejects `ADMIN` creation | **PASS** | `UserService::createUser()`, verified in M6 & M13 Apache HTTP |
| **FR-010** | Edit user & switch role strictly between `REPORTER` and `TECHNICIAN` | **PASS** | `UserService::updateUser()`, verified in M6 (90/90) |
| **FR-011** | Disable (`is_active=false`) and reactivate (`is_active=true`) eligible accounts | **PASS** | `UserService::updateUserStatus()`, verified in M6 (90/90) |
| **FR-012** | Soft delete user (`deleted_at` + permanent email reservation via `UNIQUE`) | **PASS** | `UserService::deleteUser()`, verified in M6 (90/90) |
| **FR-013** | Authenticated `GET /api/v1/categories` returning 6 predefined categories | **PASS** | `CategoryController::index()`, verified in M7 (20/20) & M13 Apache HTTP |
| **FR-014** | No category management in v1.0 & `ON DELETE RESTRICT` FK | **PASS** | No write routes on `/categories` (`405`), M3 FK `RESTRICT` + M7 |
| **FR-015** | Offline Android SQLite category caching & pre-sync draft guard | **NOT APPLICABLE** | Android client local SQLite (`CachedComplaintCategory`) scope only |
| **FR-016** | Offline Android SQLite `ComplaintDraft` CRUDS with per-user `userId` isolation | **NOT APPLICABLE** | Android client local SQLite (`ComplaintDraft`) scope only |
| **FR-017** | Submit saved draft to `POST /api/v1/complaints` (backend validation; client preserves draft on error) | **PARTIAL** | Backend `POST /complaints` validation **PASS** (M8 & M13 Apache); Android draft retention lives in Android app |
| **FR-018** | Reporter submits complaint (mandatory category/fields, optional photo ≤ 5 MB) | **PASS** | `ComplaintService::createComplaint()`, M8 (38/38) & M13 Apache multipart upload |
| **FR-019** | Reporter views/filters own complaints (`AND` logic on keyword, status, category) | **PASS** | `ComplaintModel::listFiltered()`, verified in M8 & M13 Apache HTTP |
| **FR-020** | Admin complaint CRUDS (incl. optional `reporter_id = NULL`, XOR triggers, cascade delete + file cleanup) | **PASS** | `ComplaintService`, migrations `009_`–`010_`, M3, M8 & M13 Apache HTTP |
| **FR-021** | Assign & reassign active Technician (`ASSIGNMENTS.complaint_id` `UNIQUE`, notifications, history) | **PASS** | `AssignmentService::assignTechnician()`, M9 (33/33) & M13 Apache HTTP |
| **FR-022** | Technician views & searches only currently assigned tasks (no category filter) | **PASS** | `GET /api/v1/technician/tasks` with `search`/`keyword` + isolation, M9, M13 Sec & Apache |
| **FR-023** | Submit completion report (mandatory photo + remark, `PENDING`, DB rollback photo cleanup) | **PASS** | `CompletionWorkflowService::submitCompletionReport()`, M10 (52/52) & M13 Apache |
| **FR-024** | View completion reports & stream authenticated private complaint/report images | **PASS** | `GET /complaints/{id}/completion-reports` & `*/photo` endpoints, M10 & M13 Apache |
| **FR-025** | Admin approves completion report (`APPROVED`) and marks `COMPLETED` (terminal) | **PASS** | `CompletionWorkflowService::updateComplaintStatus()`, M10 & M13 Apache |
| **FR-026** | Admin requests rework (`REWORK_REQUESTED` + mandatory remark, notifies Technician) | **PASS** | `CompletionWorkflowService::requestRework()`, M10 & M13 Apache |
| **FR-027** | Admin closes complaint (`CLOSED` + mandatory `admin_closure_remark`, notifies Reporter if non-null) | **PASS** | `CompletionWorkflowService::updateComplaintStatus()`, M10 & M13 Apache |
| **FR-028** | Immutable `COMPLAINT_STATUS_HISTORY` & terminal state transition protection | **PASS** | Rejected transitions return `409`; no edit/delete history routes; M10 & M13 Apache |
| **FR-029** | Event-driven non-duplicate notification generation (incl. reassignment unassignment & Admin null skip) | **PASS** | `NotificationService`, verified in M8, M9, M10, M11 (32/32) |
| **FR-030** | Retrieve & mark own notifications read (`GET /notifications`, `PATCH /notifications/{id}/read`, `404` concealment) | **PASS** | `NotificationController`, verified in M11 (32/32), M13 Sec & Apache |
| **FR-031** | Role-specific database-backed dashboards (`GET /api/v1/dashboard` for all 3 roles) | **PASS** | `DashboardModel` & `DashboardService`, verified in M11 (32/32) & M13 Apache |

---

## 5. Nonfunctional Requirements Compliance Matrix (`NFR-001` – `NFR-010`)

| Req ID | Category | Requirement Summary | Status | Evidence / Limitations |
|---|---|---|---|---|
| **NFR-001** | Performance | Normal API requests respond within 2s under academic load (`[Proposed Test Target]`) | **PARTIAL** | All local CLI & Apache HTTP smoke calls completed cleanly without timeout (<1s/request observed in single-user runs); formal concurrent load benchmarking was not performed. |
| **NFR-002** | Security | Passwords hashed via `password_hash()` (`PASSWORD_DEFAULT`) and never exposed/logged | **PASS** | Checked across `UserModel`, `AuthService`, `UserService`, `AdminSeeder` |
| **NFR-003** | Security | Bearer JWT validation, active DB status, role & ownership enforcement | **PASS** | Verified in M5–M13 suites + M13 security & Apache HTTP tests |
| **NFR-004** | Security | PDO prepared statements (`EMULATE_PREPARES=false`) & MIME/size/content upload validation | **PASS** | Checked in `Database`, `ImageStorage`, all `*Model` classes, M8/M10/M13 |
| **NFR-005** | Data Integrity | MySQL FK rules (`RESTRICT`, `SET NULL`, `CASCADE`), `UNIQUE`, XOR triggers, transactions | **PASS** | Verified in M3 (122 assertions) and clean-DB migration check |
| **NFR-006** | Reliability | Preserve local SQLite drafts & photos on submission error | **NOT APPLICABLE** | Android client SQLite behavior |
| **NFR-007** | Compatibility | Android Jetpack Compose + MVVM + Navigation Compose client | **NOT APPLICABLE** | Android client architecture |
| **NFR-008** | Usability | English API/validation messages and server-side field error reporting | **PASS** | Checked in `Validator`, `HttpException`, `ErrorHandler`, controllers/services |
| **NFR-009** | Availability | Local XAMPP academic demonstration scope (no production SLA) | **PASS** | Confirmed; local XAMPP Apache + MariaDB setup verified |
| **NFR-010** | Backup & Recovery | Documented local backup/restore (`mysqldump` / phpMyAdmin + `storage/uploads/`) | **PASS** | Documented in [README.md](../README.md) |

---

## 6. Clean-Database, Syntax Lint & Regression Summary

1. **PHP Syntax Lint (`C:\xampp\php\php.exe -l`):** `66` PHP files checked across `config/`, `database/`, `public/`, `routes/`, `src/`, and `tests/` — **0 syntax errors**.
2. **Clean-Database Migration & Seeder Verification (`campusfix_test_m13_clean`):**
   - Executed `MigrationRunner::migrate()` cleanly (`10` SQL migrations producing `9` tables: 8 SRS business tables + `schema_migrations`), verified idempotent re-run (`0` pending), executed `CategorySeeder` twice (`inserted: 6` then `inserted: 0, skipped: 6`), and provisioned an Admin via `AdminSeeder`, then dropped the ephemeral test database.
3. **Complete Test Suite Execution (After Final Code Edits):**

| Suite | Mode | Passed | Failed |
|---|---|---:|---:|
| `tests/Milestone2FoundationTest.php` | CLI Unit / App Handle | 33 | 0 |
| `tests/Milestone3DatabaseTest.php` | CLI Isolated (16) + Live MySQL (106) | 122 | 0 |
| `tests/Milestone4RoutingValidationTest.php` | CLI Unit / App Handle | 50 | 0 |
| `tests/Milestone5AuthenticationTest.php` | CLI App Handle + Ephemeral MySQL | 71 | 0 |
| `tests/Milestone6UserManagementTest.php` | CLI App Handle + Ephemeral MySQL | 90 | 0 |
| `tests/Milestone7CategoriesTest.php` | CLI App Handle + Ephemeral MySQL | 20 | 0 |
| `tests/Milestone8ComplaintManagementTest.php` | CLI App Handle + Ephemeral MySQL | 38 | 0 |
| `tests/Milestone9AssignmentTest.php` | CLI App Handle + Ephemeral MySQL | 33 | 0 |
| `tests/Milestone10CompletionWorkflowTest.php` | CLI App Handle + Ephemeral MySQL | 52 | 0 |
| `tests/Milestone11NotificationsDashboardTest.php` | CLI App Handle + Ephemeral MySQL | 32 | 0 |
| `tests/Milestone13SecurityAuditTest.php` | CLI Security & FR-022 Audit | 31 | 0 |
| `tests/Milestone13ApacheHttpSmokeTest.php` | **Real Apache 2.4.71 HTTP (`curl`)** | 56 | 0 |
| **Total Across Milestones 2–13** | | **628** | **0** |

---

## 7. Remaining Manual Host Setup Notes (Outside Git Repository)

To access `http://campusfix-api.local/api/v1` directly from browsers or Android emulators/devices via the user's normal XAMPP Control Panel session (without temporary test VirtualHost wrappers), complete these two host-machine steps documented in [README.md](../README.md):

1. Add the `<VirtualHost *:80>` block for `ServerName campusfix-api.local` pointing `DocumentRoot` to `C:/Playground/PAMfinal/API_CampusFix/public` inside `C:\xampp\apache\conf\extra\httpd-vhosts.conf`.
2. Add `127.0.0.1 campusfix-api.local` to `C:\Windows\System32\drivers\etc\hosts` (as Administrator) and restart Apache in XAMPP Control Panel.
3. Ensure `.env` exists locally (copied from `.env.example`) with a unique `JWT_SECRET` (≥ 32 chars for `HS256`, ≥ 48 for `HS384`, ≥ 64 for `HS512`) and an initial Admin provisioned via `database/seeds/seed_admin.php`.
