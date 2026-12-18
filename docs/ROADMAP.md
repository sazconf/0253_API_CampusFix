# CampusFix API — Development Roadmap & Commit Log

## Development Strategy

- **Incremental delivery:** Work through 13 small, verifiable milestones without jumping ahead.
- **Commit discipline:** Target **45+ genuine, meaningful commits** using Conventional Commit messages (`chore:`, `docs:`, `feat:`, `fix:`, `refactor:`, `test:`).
- **Branch stability:** Keep `main` stable and push completed milestones regularly. Use feature branches for substantial tasks.
- **No fabricated history:** Commit only after logically complete, verified changes.

---

## Milestone Checklist

### Milestone 1: Repository Initialization & Project Documentation
- [x] Inspect workspace and initialize Git repository on `main` with GitHub remote
- [x] Create modular backend directory structure (`config/`, `database/`, `public/`, `routes/`, `src/`, `storage/`, `tests/`)
- [x] Add `.gitignore` and `.env.example`
- [x] Create `README.md` with project overview, stack, architecture, and local XAMPP setup
- [x] Create `docs/ROADMAP.md` checklist and commit log

### Milestone 2: PHP Application Foundation & Configuration
- [x] Add `composer.json` (PSR-4 autoloading + `vlucas/phpdotenv`) and bootstrap entrypoint (`src/Application.php`)
- [x] Implement environment variable loader and validator (`src/Utils/Env.php`)
- [x] Create centralized application, database, auth, upload, and CORS config (`config/app.php`, `src/Utils/Config.php`)
- [x] Add Apache `.htaccess` and `public/index.php` front controller
- [x] Add structured file logging utility (`src/Utils/Logger.php`)
- [x] Implement basic request wrapper, centralized JSON response, `HttpException`, error handler, and `/api/v1/health` endpoint
- [x] Add Milestone 2 foundation tests and verify health endpoint locally

### Milestone 3: Database Schema & Connection
- [x] Implement PDO database connection manager and transaction helper (`src/Utils/Database.php`)
- [x] Create migration for `users` table (`name VARCHAR(150)`, `email VARCHAR(191) UNIQUE` permanently reserved on soft delete; canonical roles `REPORTER`, `ADMIN`, `TECHNICIAN`; active status; `deleted_at`)
- [x] Create migration for `auth_tokens` table (hashed 7-day refresh tokens, `expires_at`, `revoked_at`, `ON DELETE CASCADE`)
- [x] Create migration for `complaint_categories` table (`id` PK, `name VARCHAR(100) UNIQUE NOT NULL`, `description VARCHAR(255) NOT NULL`, `created_at NOT NULL`, no `updated_at`; 6 predefined seeded categories; no category-management UI in v1.0)
- [x] Create migration for `complaints` table (`title VARCHAR(200)`, `location VARCHAR(200)`; canonical statuses `UNDER_REVIEW`, `ASSIGNED_IN_PROGRESS`, `COMPLETED`, `CLOSED`; mandatory `category_id` `RESTRICT`; nullable `reporter_id` `SET NULL` and `created_by_admin_id` `RESTRICT` with creator XOR rule enforced via MariaDB `BEFORE INSERT`/`UPDATE` triggers; indexes on FKs, status, category, reporter)
- [x] Create migration for `assignments` table (`complaint_id` `UNIQUE` & `CASCADE`, `technician_id`/`assigned_by_admin_id` `RESTRICT`, `assigned_at`; one current assignment record per complaint)
- [x] Create migration for `completion_reports` (`CASCADE` from complaint, `technician_id`/`reviewed_by_admin_id` `RESTRICT`, `review_status VARCHAR(20) DEFAULT 'PENDING'`, `review_remark`, `reviewed_at`), `notifications` (`title VARCHAR(150)`, nullable `read_at`, `CASCADE` from user & complaint), and `complaint_status_history` (`CASCADE` from complaint, `changed_by_user_id` `RESTRICT`, `old_status`, `new_status`, `remark`, `created_at`) tables
- [x] Add migration runner (`src/Database/MigrationRunner.php`, `database/migrate.php`), idempotent category seeder, and controlled out-of-band CLI Admin provisioning seeder (`database/seeds/seed_categories.php`, `database/seeds/seed_admin.php`) + Milestone 3 integration tests (`tests/Milestone3DatabaseTest.php`)

### Milestone 4: API Routing & Validation
- [x] Implement centralized JSON API response and error handler (`src/Utils/Response.php`, `src/Utils/ErrorHandler.php`, `src/Utils/HttpException.php`)
- [x] Implement HTTP request wrapper with JSON/form bodies, query params, headers, Bearer token, immutable route params, and middleware attributes (`src/Utils/Request.php`)
- [x] Implement lightweight modular API router (`src/Routing/Router.php`, `routes/api.php`) supporting `GET`/`POST`/`PATCH`/`PUT`/`DELETE`, `{param}` extraction, route groups, 404/405 differentiation, and static-over-param precedence
- [x] Implement reusable FIFO middleware pipeline and extracted `CorsMiddleware` (`src/Middleware/MiddlewareInterface.php`, `src/Middleware/MiddlewarePipeline.php`, `src/Middleware/CorsMiddleware.php`)
- [x] Implement reusable declarative request validation foundation (`src/Validators/Validator.php`, `src/Validators/ValidationResult.php`, `src/Validators/AbstractValidator.php`) + Milestone 4 tests (`tests/Milestone4RoutingValidationTest.php`)

### Milestone 5: Authentication & Authorization
- [x] Implement 15-minute JWT access token service via `firebase/php-jwt` (`src/Services/JwtService.php`) and 7-day SHA-256 hashed opaque refresh token persistence (`src/Models/AuthTokenModel.php` with atomic revocation & `revokeAllForUser()` helper)
- [x] Implement Reporter public registration (`POST /api/v1/auth/register`) enforcing server-side `REPORTER` role assignment and rejecting `ADMIN`/`TECHNICIAN` registration attempts
- [x] Implement login (`POST /api/v1/auth/login`), atomic transactional refresh-token rotation (`POST /api/v1/auth/refresh`), and single-session logout (`POST /api/v1/auth/logout`)
- [x] Implement authentication middleware (`src/Middleware/AuthMiddleware.php`) validating Bearer JWT and active/non-deleted database user status
- [x] Implement role-based authorization middleware (`src/Middleware/RoleMiddleware.php`) enforcing canonical database roles (`REPORTER`, `ADMIN`, `TECHNICIAN`)
- [x] Add authentication and authorization verification tests (`tests/Milestone5AuthenticationTest.php`, 71/71 assertions passing)

### Milestone 6: User Management (Admin)
- [x] Extend `UserModel` with search (`name`/`email`), `REPORTER`/`TECHNICIAN` role filtering, soft-delete exclusion, pagination, whitelisted updates, status toggling, and atomic soft deletion (`src/Models/UserModel.php`)
- [x] Implement `UserService` enforcing Admin protection rules (Admin accounts provisioned outside the app; API rejects creating `ADMIN`, promoting `REPORTER`/`TECHNICIAN` to `ADMIN`, modifying/deleting existing `ADMIN` accounts, or mass-assigning protected fields; permanent reserved email enforcement)
- [x] Implement Admin user listing, search, pagination, and detail retrieval (`GET /api/v1/users`, `GET /api/v1/users/{id}`)
- [x] Implement Admin `TECHNICIAN`/`REPORTER` creation (`POST /api/v1/users`) and partial profile editing + `REPORTER` ↔ `TECHNICIAN` role switching (`PATCH /api/v1/users/{id}`)
- [x] Implement transactional disable/reactivate (`PATCH /api/v1/users/{id}/status`) and soft deletion (`DELETE /api/v1/users/{id}`) with atomic refresh-token revocation via `AuthTokenModel::revokeAllForUser()`
- [x] Add user management integration & rollback tests (`tests/Milestone6UserManagementTest.php`, 90/90 assertions passing)

### Milestone 7: Complaint Management
- [x] Implement authenticated `GET /api/v1/categories` endpoint (accessible to `REPORTER`, `ADMIN`, and `TECHNICIAN`; no category-management UI in v1.0) (`CategoryModel`, `CategoryController`, `Milestone7CategoriesTest.php`)
- [x] Implement secure image upload (`src/Utils/ImageStorage.php`) & authenticated private image serving utility (`GET /api/v1/complaints/{id}/photo`, `GET /api/v1/completion-reports/{id}/photo`, `Response::binary()`) (JPEG/PNG/WebP, max 5 MB, MIME/size/content validation, private storage directory)
- [x] Implement `ComplaintModel`, `ComplaintStatusHistoryModel`, `NotificationModel`, `NotificationService`, and `ComplaintService` (validating `category_id` against `complaint_categories`, recording initial `UNDER_REVIEW` status history, and preserving history on ordinary edits without status changes)
- [x] Implement Reporter complaint submission (with mandatory category and optional photo) and own-complaint listing/detail with combined `AND` filtering (keyword, status, category)
- [x] Implement Admin complaint CRUDS (including creating complaints without a Reporter, selecting/changing mandatory category, and combined `AND` filtering by keyword, status, and category)
- [x] Implement safe complaint hard-deletion (Admin confirmation, cascading dependent records, and deleting unreferenced complaint-linked image files)
- [x] Add complaint management tests (`tests/Milestone8ComplaintManagementTest.php`, 38/38 assertions passing)

### Milestone 8: Technician Assignments
- [x] Implement `AssignmentModel` enforcing one current assignment record per complaint (`complaint_id` `UNIQUE`; insert on first assignment, update in place on reassignment)
- [x] Implement `AssignmentService` using DB transactions and locking/validation to enforce single current assignment per complaint and active-Technician checks
- [x] Implement Admin assign/reassign endpoint (`POST /api/v1/complaints/{id}/assign`) updating the current assignment record in place while preserving status history and completion reports
- [x] Implement Technician assigned-tasks listing (`GET /api/v1/technician/tasks`) and task-detail scope enforcement
- [x] Add assignment tests (`tests/Milestone9AssignmentTest.php`, 33/33 assertions passing)

### Milestone 9: Completion Reports
- [x] Implement `CompletionReportModel` (preserving multiple historical completion reports per complaint with `review_status` `PENDING`/`APPROVED`/`REWORK_REQUESTED`)
- [x] Implement `CompletionWorkflowService` (mandatory JPEG/PNG/WebP photo <= 5 MB, mandatory remark, assigned-Technician check, no auto-status change, supports resubmission after Admin rework)
- [x] Implement Technician completion report submission endpoint (`POST /api/v1/complaints/{id}/completion-report`)
- [x] Implement Admin/Reporter/Technician completion report retrieval & authenticated image serving endpoints (`GET /complaints/{id}/completion-reports`, `/complaints/{id}/photo`, `/completion-reports/{id}/photo`)
- [x] Add completion report tests (`tests/Milestone10CompletionWorkflowTest.php`, 52/52 assertions passing)

### Milestone 10: Status Management & Business Rules
- [x] Implement `ComplaintStatusHistoryModel` (immutable history; initial status + every status transition; no history row for ordinary edits without status changes)
- [x] Implement status transition state machine (`UNDER_REVIEW` → `ASSIGNED_IN_PROGRESS` / `CLOSED`; `ASSIGNED_IN_PROGRESS` → `COMPLETED` / `CLOSED`)
- [x] Implement Admin rework request endpoint (`POST /api/v1/complaints/{id}/rework` setting `review_status = REWORK_REQUESTED` with mandatory `review_remark`, `reviewed_by_admin_id`, `reviewed_at`, keeping status `ASSIGNED_IN_PROGRESS`)
- [x] Enforce mandatory Admin remark when closing a complaint and immutability of terminal states (`COMPLETED`, `CLOSED`)
- [x] Implement Admin status review/update endpoint and history endpoint (`PATCH /complaints/{id}/status`, `GET /complaints/{id}/history`)
- [x] Add status transition and business rule tests (`tests/Milestone10CompletionWorkflowTest.php`)

### Milestone 11: Notifications
- [x] Implement `NotificationModel` and `NotificationService` (supporting nullable `read_at` and per-recipient records)
- [x] Hook notification triggers: new complaint → all active Admins, assignment/reassignment → newly assigned Technician + previously assigned Technician (unassigned, no duplicates), completion report → all active Admins, rework request → currently assigned Technician, status change → associated Reporter (skipped when `reporter_id` is `NULL`)
- [x] Implement user notifications listing (`GET /api/v1/notifications`) and mark-as-read (`PATCH /api/v1/notifications/{id}/read`) endpoints (`NotificationController`, scoped to authenticated user; no push or polling)
- [x] Add notification tests (`tests/Milestone11NotificationsDashboardTest.php`)

### Milestone 12: Dashboard Endpoints
- [x] Implement database-backed Reporter dashboard summary endpoint (`GET /api/v1/dashboard`, `DashboardModel`, `DashboardService`, `DashboardController`)
- [x] Implement database-backed Admin dashboard summary endpoint (`GET /api/v1/dashboard`)
- [x] Implement database-backed Technician dashboard summary endpoint (`GET /api/v1/dashboard`)
- [x] Add dashboard aggregation tests (`tests/Milestone11NotificationsDashboardTest.php`, 32/32 assertions passing)

### Milestone 13: Validation, Security, Integration Testing & Final Documentation
- [x] Audit input validation, SQL injection protection (prepared statements), upload security, headers/error concealment, JWT key lengths, FR-022 task search, and authorization boundaries (`tests/Milestone13SecurityAuditTest.php`, 31/31 assertions passing)
- [x] Run end-to-end API integration test suite across all roles and workflows, including real Apache HTTP smoke testing (`tests/Milestone13ApacheHttpSmokeTest.php`, 56/56 passing; 628/628 total M2–M13 assertions passing; clean DB + 66-file `php -l` verified)
- [x] Document complete API endpoints, Apache/XAMPP setup, and final SRS compliance audit ([CampusFix_Final_Compliance_Audit.md](CampusFix_Final_Compliance_Audit.md) & `README.md`)

---

## Commit Log

| # | Milestone | Hash | Commit Message | Notes |
|---|-----------|------|----------------|-------|
| 1 | M1 | `8b1d2f7` | `chore: initialize API repository structure and config templates` | `.gitignore`, `.env.example`, modular directory `.gitkeep` files |
| 2 | M1 | `0aefb3f` | `docs: add existing system architecture, ERD, and wireframe diagrams` | Pre-existing PlantUML diagrams and `erd.md` under `docs/` |
| 3 | M1 | `3023466` | `docs: add README with XAMPP setup and development roadmap` | `README.md` and `docs/ROADMAP.md` |
| 4 | M2 | `3425762` | `chore: clarify gitignore for .env.example and align VirtualHost URL config` | Added `!.env.example`, set `http://campusfix-api.local` and `/api/v1` |
| 5 | M2 | `a02c554` | `chore: configure Composer PSR-4 autoloading and install phpdotenv` | `composer.json` and `composer.lock` with `vlucas/phpdotenv` |
| 6 | M2 | `36208a8` | `feat: add environment loader, validator, and centralized app configuration` | `Env`, `Config`, and `config/app.php` |
| 7 | M2 | `67abc8e` | `feat: add centralized request, JSON response, logger, and error handlers` | `Request`, `Response`, `HttpException`, `Logger`, `ErrorHandler` |
| 8 | M2 | `87860b6` | `feat: add public entry point, Apache rewrite rules, and health endpoint` | `public/.htaccess`, `public/index.php`, `Application`, `HealthController` |
| 9 | M2 | `a7caf03` | `fix: quote APP_NAME value in .env.example for phpdotenv parser compatibility` | Quoted `APP_NAME="CampusFix API"` |
| 10 | M2 | `843940d` | `test: add Milestone 2 foundation and health endpoint verification tests` | `tests/Milestone2FoundationTest.php` (33/33 assertions passing) |
| 11 | M2 | `a861527` | `docs: update roadmap progress and commit log for Milestone 2` | Milestone 2 completion checklist update |
| 12 | Docs | `99dfe54` | `docs: add completion report and notification sequence diagrams` | Populated sequence diagrams `3_` and `7_` |
| 13 | Docs | `eaf5033` | `docs: finalize CampusFix v1.0 requirements baseline` | Consolidated SRS baseline, categories, `OI-01`–`OI-08`, `INC-01` |
| 14 | Docs | `2f74738` | `docs: update ERD assignments, nullable FKs, and field names` | Initial ERD schema alignment pass |
| 15 | Docs | `f3477b5` | `docs: finalize validated CampusFix ERD structure and constraints` | Finalized 8-table ERD constraints and `ON DELETE` rules |
| 16 | Docs | `7f20cef` | `docs: reconcile Class Diagram, ERD XOR constraint, and docs with SRS v2.0` | Class Diagram, ERD creator XOR rule, and SRS v2.0 parity |
| 17 | Docs | `8b17603` | `docs: add sequence diagrams 8 through 12 for complete use-case coverage` | Added sequence diagrams `8_`–`12_` |
| 18 | M3 | `b7639ca` | `feat: implement PDO database connection and transaction manager` | `src/Utils/Database.php` with sanitized errors & transactions |
| 19 | M3 | `e6a9dde` | `feat: add CampusFix database schema migrations` | Migrations `001_`–`008_` for all 8 SRS MySQL tables |
| 20 | M3 | `66e1f49` | `feat: add migration runner and migration tracking` | `src/Database/MigrationRunner.php` and `database/migrate.php` |
| 21 | M3 | `f92c943` | `feat: add complaint category and admin seeders` | `CategorySeeder`, `AdminSeeder`, CLI scripts, `.env.example` notes |
| 22 | M3 | `0128ff5` | `fix: enforce complaint creator XOR via MariaDB triggers instead of CHECK` | Replaced incompatible `CHECK` on `SET NULL` column with triggers `009_`–`010_` |
| 23 | M3 | `93068ff` | `test: add Milestone 3 database integration tests` | `tests/Milestone3DatabaseTest.php` (16 isolated + 106 live MySQL assertions) |
| 24 | M3 | `09103b4` | `docs: document Milestone 3 database setup and progress` | `README.md` & `docs/ROADMAP.md` Milestone 3 setup guide |
| 25 | M4 | `613d57f` | `feat: add middleware pipeline` | `MiddlewareInterface`, `MiddlewarePipeline`, `CorsMiddleware` |
| 26 | M4 | `7bc76e7` | `feat: implement modular API router` | `Router` (verbs, `{param}`, groups, 404/405) & `Request` params/attributes |
| 27 | M4 | `0881739` | `feat: implement reusable request validation` | `Validator`, `ValidationResult`, `AbstractValidator` |
| 28 | M4 | `d55006d` | `refactor: integrate router with API application` | `routes/api.php` & refactored `Application` dispatcher |
| 29 | M4 | `9bb7523` | `test: add Milestone 4 routing and validation tests` | `tests/Milestone4RoutingValidationTest.php` (50/50 assertions passing) |
| 30 | M4 | `5d80418` | `docs: document Milestone 4 API infrastructure` | `README.md` & `docs/ROADMAP.md` Milestone 4 guide |
| 31 | M5 | `881bcc2` | `feat: add JWT token service` | Installed `firebase/php-jwt` v7.3.1, added `JwtService`, `HttpException::conflict()`, config/env templates |
| 32 | M5 | `a16f785` | `feat: implement user registration and login` | `UserModel`, `AuthTokenModel`, `AuthService`, `AuthController`, `/auth/register`, `/auth/login` |
| 33 | M5 | `8230e6f` | `feat: implement refresh token rotation and logout` | Transactional `FOR UPDATE` rotation, single-session logout, `/auth/refresh`, `/auth/logout` |
| 34 | M5 | `ff643d1` | `feat: add authentication and role middleware` | `AuthMiddleware` & `RoleMiddleware` enforcing canonical DB status and roles |
| 35 | M5 | `36a7af9` | `test: add authentication and authorization tests` | `tests/Milestone5AuthenticationTest.php` (71/71 assertions passing) |
| 36 | M5 | `c744bc1` | `docs: document Milestone 5 authentication` | `README.md` & `docs/ROADMAP.md` Milestone 5 guide |
| 37 | M6 | `dbef786` | `feat: add user management data access` | `UserModel` listing, search, role filtering, pagination, update, status, soft delete |
| 38 | M6 | `7b87a3f` | `feat: implement admin user management service` | `UserService` RBAC rules, mass-assignment guards, transactional token revocation |
| 39 | M6 | `b907b0f` | `feat: add admin user management endpoints` | `UserController` & Admin-only `/api/v1/users` routes |
| 40 | M6 | `a32cf39` | `test: add user management integration tests` | `tests/Milestone6UserManagementTest.php` (90/90 assertions passing) |
| 41 | M6 | `9eeba2d` | `docs: document Milestone 6 user management` | `README.md` & `docs/ROADMAP.md` Milestone 6 guide |
| 42 | M7 | `0cc1163` | `feat: add authenticated complaint categories endpoint` | `CategoryModel`, `CategoryController`, `GET /api/v1/categories` |
| 43 | M7 | `ca41da9` | `test: add category API tests` | `tests/Milestone7CategoriesTest.php` (20/20 assertions passing) |
| 44 | M7 | `5154fd2` | `docs: document category retrieval API` | `README.md` & `docs/ROADMAP.md` category API notes |
| 45 | M8 | `8315397` | `feat: add secure complaint image upload` | `src/Utils/ImageStorage.php` (private storage, MIME/content/size guards) |
| 46 | M8 | `4eda48d` | `feat: implement complaint management data access` | `ComplaintModel`, `ComplaintStatusHistoryModel`, `CompletionReportModel`, `NotificationModel`, `NotificationService` |
| 47 | M8 | `4e399b1` | `feat: add complaint submission, tracking, and admin CRUD endpoints` | `ComplaintService`, `ComplaintController`, `/api/v1/complaints` routes |
| 48 | M8 | `7160b38` | `test: add complaint management integration tests` | `tests/Milestone8ComplaintManagementTest.php` (38/38 assertions passing) |
| 49 | M8 | `afe1e91` | `docs: document complaint management API` | `README.md` & `docs/ROADMAP.md` complaint API notes |
| 50 | M9 | `2478b92` | `feat: implement technician assignment and reassignment` | `AssignmentModel`, `AssignmentService` (in-place single assignment + notifications) |
| 51 | M9 | `f523fd7` | `feat: add technician assigned task endpoint` | `AssignmentController`, `/complaints/{id}/assign`, `/technician/tasks` |
| 52 | M9 | `1e6e20c` | `test: add assignment and task isolation tests` | `tests/Milestone9AssignmentTest.php` (33/33 assertions passing) |
| 53 | M9 | `3c771e9` | `docs: document assignment workflow` | `README.md` & `docs/ROADMAP.md` assignment notes |
| 54 | M10 | `c06feff` | `feat: add authenticated private image serving` | `Response::binary()` raw streaming helper |
| 55 | M10 | `5c7f7d4` | `feat: implement completion report, review, rework, and status workflow` | `CompletionWorkflowService`, `CompletionWorkflowController`, 7 M10 routes |
| 56 | M10 | `c4de5fa` | `test: add completion workflow integration tests` | `tests/Milestone10CompletionWorkflowTest.php` (52/52 assertions passing) |
| 57 | M10 | `31e24dd` | `docs: document completion and status workflow` | `README.md` & `docs/ROADMAP.md` workflow notes |
| 58 | M11 | `2f91ce1` | `feat: implement database-backed notifications` | `NotificationController`, `GET /notifications`, `PATCH /notifications/{id}/read` |
| 59 | M11 | `26848ac` | `feat: add role-specific dashboard summaries` | `DashboardModel`, `DashboardService`, `DashboardController`, `GET /dashboard` |
| 60 | M11 | `5926987` | `test: add notification and dashboard tests` | `tests/Milestone11NotificationsDashboardTest.php` (32/32 assertions passing) |
| 61 | M11 | `839e137` | `docs: document notifications and dashboards` | `README.md` & `docs/ROADMAP.md` notifications and dashboard notes |
| 62 | M13 | `da65d15` | `fix: address final security audit findings` | Debug path concealment, `X-Content-Type-Options`/`X-Frame-Options`, dotfile block, JWT key policy, FR-022 task search |
| 63 | M13 | `84ecf25` | `test: add final Apache HTTP smoke tests` | `tests/Milestone13SecurityAuditTest.php` (31/31) & `tests/Milestone13ApacheHttpSmokeTest.php` (56/56) |
| 64 | M13 | `75c5fe4` | `docs: add final SRS compliance audit` | `docs/CampusFix_Final_Compliance_Audit.md` (`FR-001`–`FR-031`, `NFR-001`–`NFR-010`, Apache E2E, security fixes) |
