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
- [ ] Add `composer.json` (autoloading / optional minimal tooling) and bootstrap entrypoint
- [ ] Implement environment variable loader (`.env` parser)
- [ ] Create centralized application, database, auth, and upload config files in `config/`
- [ ] Add Apache `.htaccess` and `public/index.php` front controller skeleton
- [ ] Add structured file logging utility

### Milestone 3: Database Schema & Connection
- [ ] Implement PDO database connection manager and transaction helper
- [ ] Create migration for `users` table (roles, active status, soft delete)
- [ ] Create migration for `complaints` table
- [ ] Create migration for `assignments` table (active flag & history)
- [ ] Create migration for `completion_reports`, `notifications`, and `complaint_status_history` tables
- [ ] Add database schema runner / seed script for initial Admin and sample users

### Milestone 4: API Routing & Response Conventions
- [ ] Implement centralized JSON API response and error handler
- [ ] Implement custom exception classes (validation, auth, forbidden, not found, conflict)
- [ ] Implement HTTP request wrapper (JSON body, query params, multipart files, headers)
- [ ] Implement modular router (`routes/api.php`) with middleware support and health-check endpoint
- [ ] Implement CORS middleware and centralized input/file validation helpers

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

| # | Milestone | Commit Message | Notes |
|---|-----------|----------------|-------|
| 1 | M1 | `chore: initialize API repository structure and config templates` | `.gitignore`, `.env.example`, modular directory `.gitkeep` files |
| 2 | M1 | `docs: add existing system architecture, ERD, and wireframe diagrams` | Pre-existing PlantUML diagrams and `erd.md` under `docs/` |
| 3 | M1 | `docs: add README with XAMPP setup and development roadmap` | `README.md` and `docs/ROADMAP.md` |
