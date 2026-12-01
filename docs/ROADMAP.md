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
- [ ] Implement PDO database connection manager and transaction helper
- [ ] Create migration for `users` table (roles, active status, soft delete)
- [ ] Create migration for `complaints` table
- [ ] Create migration for `assignments` table (active flag & history)
- [ ] Create migration for `completion_reports`, `notifications`, and `complaint_status_history` tables
- [ ] Add database schema runner / seed script for initial Admin and sample users

### Milestone 4: API Routing & Response Conventions
- [x] Implement centralized JSON API response and error handler (established in M2)
- [ ] Implement specific domain exception classes / extended validation & conflict error helpers
- [x] Implement HTTP request wrapper (JSON body, query params, multipart files, headers) (established in M2)
- [ ] Implement modular router (`routes/api.php`) with middleware pipeline support
- [ ] Extract dedicated CORS middleware and implement centralized input/file validation helpers

### Milestone 5: Authentication & Authorization
- [ ] Implement token generation/verification utility and `auth_tokens` / session handling
- [ ] Implement Reporter public registration (`POST /auth/register`)
- [ ] Implement login (`POST /auth/login`) and logout (`POST /auth/logout`)
- [ ] Implement authentication middleware (`AuthMiddleware`)
- [ ] Implement role-based authorization middleware (`RoleMiddleware`)
- [ ] Add authentication endpoint verification tests

### Milestone 6: User Management (Admin)
- [ ] Implement `UserModel` with filtering, active/soft-delete scopes
- [ ] Implement `UserService` enforcing Admin protection rules (no creating/promoting Admin via normal API)
- [ ] Implement Admin user listing and detail retrieval
- [ ] Implement Admin Technician/Reporter creation and profile editing
- [ ] Implement role switching (Reporter ↔ Technician), disable/reactivate, and soft deletion
- [ ] Add user management tests

### Milestone 7: Complaint Management
- [ ] Implement secure image upload & safe deletion utility
- [ ] Implement `ComplaintModel` and `ComplaintService`
- [ ] Implement Reporter complaint submission (with optional photo) and own-complaint listing/detail
- [ ] Implement Admin complaint CRUDS (including creating complaints without a Reporter)
- [ ] Implement safe complaint deletion (cleaning up dependent records and associated image files inside a transaction)
- [ ] Add complaint management tests

### Milestone 8: Technician Assignments
- [ ] Implement `AssignmentModel` with active-assignment and history queries
- [ ] Implement `AssignmentService` enforcing single active assignment per complaint and active-Technician checks
- [ ] Implement Admin assign and reassign endpoints with history preservation
- [ ] Implement Technician assigned-tasks listing and task-detail scope enforcement
- [ ] Add assignment tests

### Milestone 9: Completion Reports
- [ ] Implement `CompletionReportModel`
- [ ] Implement `CompletionReportService` (mandatory photo, mandatory remark, assigned-Technician check, no auto-status change)
- [ ] Implement Technician completion report submission endpoint
- [ ] Implement Admin/Technician completion report retrieval endpoints
- [ ] Add completion report tests

### Milestone 10: Status Management & Business Rules
- [ ] Implement `ComplaintStatusHistoryModel`
- [ ] Implement status transition state machine (`Under Review` → `Assigned - In Progress` / `Closed`; `Assigned - In Progress` → `Completed` / `Closed`)
- [ ] Enforce mandatory Admin remark when closing a complaint and immutability of terminal states (`Completed`, `Closed`)
- [ ] Implement Admin status review/update endpoint and history endpoint
- [ ] Add status transition and business rule tests

### Milestone 11: Notifications
- [ ] Implement `NotificationModel` and `NotificationService`
- [ ] Hook notification triggers: new complaint → Admin, assignment/reassignment → Technician, completion report → Admin, status change → Reporter
- [ ] Implement user notifications listing and mark-as-read endpoints (scoped to authenticated user)
- [ ] Add notification tests

### Milestone 12: Dashboard Endpoints
- [ ] Implement database-backed Reporter dashboard summary endpoint
- [ ] Implement database-backed Admin dashboard summary endpoint
- [ ] Implement database-backed Technician dashboard summary endpoint
- [ ] Add dashboard aggregation tests

### Milestone 13: Validation, Security, Integration Testing & Final Documentation
- [ ] Audit input validation, SQL injection protection (prepared statements), upload security, and authorization boundaries
- [ ] Run end-to-end API integration test suite across all roles and workflows
- [ ] Document complete API endpoints, request/response contracts, and error codes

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
