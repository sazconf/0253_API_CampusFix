# CampusFix API

**CampusFix** is a Campus Facility Complaint and Maintenance Management System. This repository contains the modular PHP REST API backend that serves the CampusFix client application.

---

## Technology Stack

- **Backend:** PHP (REST API, modular layered architecture)
- **Database:** MySQL (accessed via PHP Data Objects / `PDO`)
- **Local Web Server:** Apache (via XAMPP)
- **Data Format:** JSON (with multipart form-data support for image uploads)
- **Dependency Management:** Composer (where needed)

---

## Architecture & Directory Structure

The API follows a layered PHP architecture separating HTTP routing, request validation, authorization, business logic, and data access:

```text
API_CampusFix/
├── config/                     # Environment & application configuration files
├── database/
│   ├── migrations/             # Versioned SQL schema & trigger migrations (001–010)
│   ├── seeds/                  # CLI seeders (categories & out-of-band Admin provisioning)
│   └── migrate.php             # CLI migration runner and status command
├── docs/                       # System architecture, ERD, sequence diagrams, wireframes, & roadmap
│   ├── ROADMAP.md              # 13-milestone development checklist & commit log
│   ├── erd.md                  # Entity Relationship Diagram
│   ├── sequence/               # PlantUML sequence diagrams
│   └── wireframes/             # PlantUML UI wireframes
├── public/                     # Web server document root (front controller & .htaccess)
├── routes/
│   └── api.php                 # Modular API route definitions (mounted under /api/v1)
├── src/
│   ├── Controllers/            # HTTP request/response handlers
│   ├── Database/               # MigrationRunner, CategorySeeder, AdminSeeder
│   ├── Middleware/             # MiddlewareInterface, MiddlewarePipeline, CorsMiddleware
│   ├── Models/                 # PDO-based data access layer
│   ├── Routing/                # Lightweight Router with route params, groups, 404/405 handling
│   ├── Services/               # Business rules & transaction orchestration
│   ├── Utils/                  # Helpers (Database, Env, Config, Request, Response, Logger)
│   └── Validators/             # Reusable Validator, ValidationResult, AbstractValidator
├── storage/
│   ├── logs/                   # Runtime logs (ignored by Git)
│   └── uploads/
│       ├── complaints/         # Uploaded complaint photos (ignored by Git)
│       └── completions/        # Uploaded completion report photos (ignored by Git)
├── tests/                      # Endpoint & integration tests
├── .env.example                # Environment configuration template
├── .gitignore                  # Git exclusion rules
└── README.md                   # Project overview & setup instructions
```

---

## Functional Baseline

### Roles
1. **Reporter** — Publicly registers an account (there is no Admin registration screen), submits facility complaints (with mandatory predefined category, manually entered location, and optional photo), manages offline local drafts using cached categories (once categories have been synchronized; existing drafts remain accessible offline even before the first sync, while creating/saving a new draft offline without cached categories is blocked with an internet-required message), views and filters their own complaints by keyword, status, and category using combined `AND` logic, and receives status notifications.
2. **Admin** — Provisioned outside the application through a controlled database seeding or deployment process. Manages Reporter and Technician accounts only (creation, editing, role changes between Reporter and Technician, disabling/reactivating, soft deletion; cannot create another Admin or promote a Reporter/Technician to Admin, and normal user-management API operations reject attempts to create or assign the Admin role). Holds full CRUDS access over complaints (including selecting a mandatory category when creating complaints without a Reporter, changing category on edit, and filtering all complaints by keyword, status, and category using combined `AND` logic), assigns/reassigns active Technicians (one current assignment record per complaint updated in place on reassignment), reviews completion reports, updates complaint statuses, and views admin dashboards.
3. **Technician** — Views only their currently assigned active tasks (including complaint category on task details), submits completion reports (mandatory photo + mandatory remark), and receives assignment notifications.

### Predefined Complaint Categories
Complaints are classified using six fixed categories seeded in `COMPLAINT_CATEGORIES` (`id`, `name VARCHAR(100) UNIQUE NOT NULL`, `description VARCHAR(255) NOT NULL`, `created_at NOT NULL`, with no `updated_at` column) and retrieved via the authenticated `GET /api/v1/categories` endpoint (accessible to all authenticated roles: Reporter, Admin, and Technician). Category is mandatory for every complaint (Reporter-created and Admin-created) and every local draft. Categories are cached locally on Android once synchronized for offline draft creation/saving; if the app is opened offline before any category sync, existing drafts remain accessible, while creating/saving new drafts is blocked with a clear message that an internet connection is required to load complaint categories. Categories cannot be managed through the application UI in v1.0, and cannot be deleted while referenced by complaints (`COMPLAINTS.category_id` uses `ON DELETE RESTRICT`):

1. **Electrical Problems** — Lights, switches, power outlets and electrical installations.
2. **Plumbing & Water** — Leaking pipes, faucets, toilets, drainage and water supply.
3. **Furniture & Fixtures** — Desks, chairs, doors, windows, cabinets and other fixtures.
4. **Building & Structural** — Walls, ceilings, floors, roofs and structural damage.
5. **Cleaning & Sanitation** — Dirty facilities, waste disposal and restroom cleanliness.
6. **IT & Network** — Campus Wi-Fi, network connections, projectors and shared IT equipment.

### Complaint Lifecycle
- **Canonical Roles:** `REPORTER`, `ADMIN`, `TECHNICIAN` (friendly labels may be used in the Android UI).
- **Canonical Statuses:** `UNDER_REVIEW`, `ASSIGNED_IN_PROGRESS`, `COMPLETED`, `CLOSED` (friendly labels may be used in the Android UI).
- **Allowed Transitions:**
  - `UNDER_REVIEW` → `ASSIGNED_IN_PROGRESS`
  - `UNDER_REVIEW` → `CLOSED` (requires Admin remark)
  - `ASSIGNED_IN_PROGRESS` → `COMPLETED`
  - `ASSIGNED_IN_PROGRESS` → `CLOSED` (requires Admin remark)
- `COMPLETED` and `CLOSED` are terminal states. Submitting a completion report does not automatically change the complaint status; an Admin must review the report and either mark the complaint `COMPLETED`, close it as `CLOSED` with a mandatory remark, or request **rework** with a mandatory remark (which keeps the complaint `ASSIGNED_IN_PROGRESS` so the Technician can submit another report while preserving historical reports).
- Every initial status and every status transition is recorded immutably in `COMPLAINT_STATUS_HISTORY`. Ordinary complaint edits without a status change do not create status-history rows.

### Authentication, Images & Notifications (v1.0)
- **Authentication:** 15-minute JWT access tokens (Bearer auth) paired with 7-day opaque refresh tokens stored hashed in MySQL (`AUTH_TOKENS`), rotated on refresh, revocable on logout (current refresh token revoked and Android Keystore tokens cleared; issued JWT may remain valid until its 15-minute expiry while protected endpoints verify active, non-deleted user status) or account deactivation (all active sessions revoked), with multiple active sessions supported.
- **Completion Reports & Rework:** Multiple completion reports per complaint are preserved (`review_status`: `PENDING`, `APPROVED`, `REWORK_REQUESTED`, with `review_remark`, `reviewed_by_admin_id`, and `reviewed_at`). Rework keeps status `ASSIGNED_IN_PROGRESS` and notifies the assigned Technician.
- **Image Storage & Security:** Complaint photos (optional) and completion photos (mandatory) accept JPEG, PNG, and WebP up to 5 MB, validated by type, size, and actual image content, stored in a private server filesystem directory and served only through authenticated API endpoints.
- **Notifications:** Active Admins receive individual records for new complaints and completion reports; newly assigned Technicians receive assignment/reassignment records and previously assigned Technicians receive unassignment notifications on reassignment; currently assigned Technicians receive rework-request notifications; associated Reporters receive status-change records (skipped when `reporter_id` is `NULL`). Includes nullable `read_at`; fetched on screen entry or manual refresh (no push or background polling).

---

## Local XAMPP + LAN Demo Setup Instructions

> **v1.0 Deployment Scope:** CampusFix v1.0 is demonstrated locally using **XAMPP** (Apache HTTP Server, PHP REST API, MySQL, and private local filesystem storage) paired with the Android Jetpack Compose + SQLite client over the local area network (LAN). There is no cloud server, cloud database, cloud file storage, VPS deployment, or public production deployment in v1.0. For physical Android devices on the same LAN, configure the device/app base URL to the host machine's LAN IP (or local DNS/VirtualHost mapping) and ensure Windows Firewall allows inbound HTTP traffic to Apache.

### Prerequisites
- [XAMPP](https://www.apachefriends.org/) with Apache (`2.4.71+` with `mod_rewrite`), MySQL/MariaDB (`10.11+`), and PHP (`8.5.13+` at `C:\xampp\php\php.exe`)
- Required PHP extensions (verify via `C:\xampp\php\php.exe -m`): `pdo_mysql`, `fileinfo`, `mbstring`, `openssl`, `curl`, `json`, `ctype`
- [Git](https://git-scm.com/)
- [Composer](https://getcomposer.org/) (used for PSR-4 autoloading, `vlucas/phpdotenv`, and `firebase/php-jwt`)

> **Note for Windows CLI users:** Invoke XAMPP's PHP binary directly via `C:\xampp\php\php.exe` (or add `C:\xampp\php` to your system `PATH`). If Composer is not installed globally, run `C:\xampp\php\php.exe composer.phar <command>`.

### 1. Clone the Repository & Install Dependencies
```powershell
git clone https://github.com/sazconf/0253_API_CampusFix.git
cd 0253_API_CampusFix
C:\xampp\php\php.exe composer.phar install
```

### 2. Configure Environment Variables
Copy `.env.example` to `.env` and fill in your local database and secret values:
```powershell
Copy-Item .env.example .env
```
Update `.env` with strong random secrets (`AUTH_TOKEN_SECRET` / `JWT_SECRET`: at least 32 characters for `HS256`, 48 for `HS384`, or 64 for `HS512`) and your local MySQL credentials (`DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`). Never commit `.env` to Git.

### 3. Create & Initialize the MySQL Database (Milestone 3)
1. Start **Apache** and **MySQL** from the XAMPP Control Panel (verified with XAMPP MariaDB `10.11.19`).
2. Open phpMyAdmin (`http://localhost/phpmyadmin`) or the MySQL CLI and create the database matching `DB_DATABASE` in `.env` (default: `campusfix_db`) with `utf8mb4_unicode_ci` collation:
   ```sql
   CREATE DATABASE IF NOT EXISTS campusfix_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
3. Run database migrations and verify status:
   ```powershell
   C:\xampp\php\php.exe database/migrate.php
   C:\xampp\php\php.exe database/migrate.php status
   ```
   This applies the 10 deterministic migrations (`001`–`010`) in `database/migrations/` and tracks executed files in the `schema_migrations` table. Re-running `database/migrate.php` is safe and skips already-executed migrations.

4. Seed the 6 predefined complaint categories (idempotent):
   ```powershell
   C:\xampp\php\php.exe database/seeds/seed_categories.php
   ```

5. Provision the initial Admin account (explicit CLI-only operation — there is no public Admin registration endpoint):
   ```powershell
   # Option A: Interactive CLI prompt
   C:\xampp\php\php.exe database/seeds/seed_admin.php

   # Option B: CLI options (or set ADMIN_SEED_NAME / ADMIN_SEED_EMAIL / ADMIN_SEED_PASSWORD in local .env)
   C:\xampp\php\php.exe database/seeds/seed_admin.php --name="CampusFix Admin" --email="admin@campusfix.local" --password="YourStrongPassword"
   ```
   Passwords are validated (minimum 8 non-whitespace characters) and hashed with `password_hash(..., PASSWORD_DEFAULT)`. Duplicate emails are skipped, and an additional active Admin is not created unless `--allow-additional` is explicitly passed.

#### Expected Database Structure
All tables use **InnoDB** and `utf8mb4_unicode_ci`:
1. `users` — Reporter, Admin, and Technician accounts (`email` `UNIQUE`, `deleted_at` soft delete).
2. `auth_tokens` — Hashed 7-day refresh tokens (`ON DELETE CASCADE` from `users`).
3. `complaint_categories` — 6 seeded fixed categories (`created_at` only; `ON DELETE RESTRICT` from `complaints`).
4. `complaints` — Facility complaints (`reporter_id` `SET NULL`, `created_by_admin_id` `RESTRICT`, `category_id` `RESTRICT`). Because MariaDB forbids `CHECK` constraints referencing an `ON DELETE SET NULL` column (`reporter_id`), creator mutual exclusivity (`reporter_id` XOR `created_by_admin_id`) is enforced at the database layer via `BEFORE INSERT` / `BEFORE UPDATE` triggers (`009_` and `010_`).
5. `assignments` — One current assignment record per complaint (`complaint_id` `UNIQUE`, `ON DELETE CASCADE`).
6. `completion_reports` — Technician completion reports with review state (`PENDING`, `APPROVED`, `REWORK_REQUESTED`).
7. `notifications` — Per-recipient notification records with nullable `read_at`.
8. `complaint_status_history` — Immutable complaint status transition log.
- *(Internal tracking table)* `schema_migrations` — Tracks executed SQL migrations and batches.

### 4. Configure Apache VirtualHost & Hosts Entry
1. Add a VirtualHost in XAMPP (`C:\xampp\apache\conf\extra\httpd-vhosts.conf`):

```apache
<VirtualHost *:80>
    ServerName campusfix-api.local
    DocumentRoot "C:/Playground/PAMfinal/API_CampusFix/public"

    <Directory "C:/Playground/PAMfinal/API_CampusFix/public">
        Options Indexes FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

2. Add the local hostname mapping to `C:\Windows\System32\drivers\etc\hosts` (as Administrator):

```text
127.0.0.1 campusfix-api.local
```

3. Restart Apache from the XAMPP Control Panel.
4. The API base URL will be:
   - `http://campusfix-api.local/api/v1` (e.g., health check: `GET http://campusfix-api.local/api/v1/health`)

> **Apache VirtualHost Troubleshooting:** Verify `C:\xampp\apache\conf\httpd.conf` uncomments `LoadModule rewrite_module modules/mod_rewrite.so` and `Include conf/extra/httpd-vhosts.conf`. Notice `DocumentRoot` points strictly to `public/`, keeping `.env`, `src/`, `config/`, and `storage/` outside the web root, while `public/.htaccess` enables `HTTP_AUTHORIZATION` passthrough, blocks dotfiles, and disables directory indexes (`Options -Indexes`).

### 5. Run Verification Tests
Run the self-contained PHP verification suites using XAMPP PHP:
```powershell
# Milestone 2 foundation & HTTP envelope tests (33 assertions)
C:\xampp\php\php.exe tests/Milestone2FoundationTest.php

# Milestone 3 PDO, migration, schema, constraint, and seeder tests (isolated + live MySQL, 122 assertions)
C:\xampp\php\php.exe tests/Milestone3DatabaseTest.php

# Milestone 4 modular routing, middleware pipeline, CORS, and validation tests (50 assertions)
C:\xampp\php\php.exe tests/Milestone4RoutingValidationTest.php

# Milestone 5 JWT, registration, login, refresh rotation, logout, and RBAC middleware tests (71 assertions)
C:\xampp\php\php.exe tests/Milestone5AuthenticationTest.php

# Milestone 6 Admin-only user management integration & transaction tests (90 assertions)
C:\xampp\php\php.exe tests/Milestone6UserManagementTest.php

# Milestone 7 authenticated complaint categories retrieval tests (20 assertions)
C:\xampp\php\php.exe tests/Milestone7CategoriesTest.php

# Milestone 8 complaint submission, photo upload, combined AND filters, and Admin CRUD tests (38 assertions)
C:\xampp\php\php.exe tests/Milestone8ComplaintManagementTest.php

# Milestone 9 technician assignment, reassignment, and task isolation tests (33 assertions)
C:\xampp\php\php.exe tests/Milestone9AssignmentTest.php

# Milestone 10 completion reports, rework, status workflow, history, and private image serving tests (52 assertions)
C:\xampp\php\php.exe tests/Milestone10CompletionWorkflowTest.php

# Milestone 11 notifications, triggers, ownership isolation, and role-specific dashboards tests (32 assertions)
C:\xampp\php\php.exe tests/Milestone11NotificationsDashboardTest.php

# Milestone 13 security hardening, header, key-length, .htaccess & FR-022 search tests (31 assertions)
C:\xampp\php\php.exe tests/Milestone13SecurityAuditTest.php

# Milestone 13 live Apache HTTP E2E smoke test via cURL against http://campusfix-api.local/api/v1 (56 assertions; requires Apache + MySQL running)
C:\xampp\php\php.exe tests/Milestone13ApacheHttpSmokeTest.php
```
> When MySQL is running, live test suites (`Milestone3`, `Milestone5`–`Milestone13`) run cleanly without leaving test data or uploaded files behind (628 assertions verified passing across M2–M13). When MySQL is stopped, isolated unit tests in M2, M3 (16 unit checks), and M4 still run.

---

## API Routing, Middleware & Validation Architecture (Milestone 4)

### 1. Modular Router (`src/Routing/Router.php` & `routes/api.php`)
- Routes are registered in [routes/api.php](routes/api.php) and mounted inside `Application` under `Config::get('app.api_prefix', '/api/v1')`.
- Supports `GET`, `POST`, `PATCH`, `PUT`, and `DELETE`, route groups (`$router->group('/prefix', $callback, $middleware)`), and `{param}` segments accessible via `$request->routeParam('id')`.
- Static routes take precedence over parameterized routes on the same path, preventing conflicts such as `/complaints/summary` vs `/complaints/{id}`.
- Unknown paths raise HTTP `404`; matched paths with an unsupported HTTP method raise HTTP `405` listing `allowed_methods`.

**How to add a new API route:**
```php
// Inside routes/api.php
$router->get('/example/{id}', [ExampleController::class, 'show'], [/* optional route middleware */]);
```

### 2. Middleware Execution Order (`src/Middleware/`)
- `Application::handle()` executes `CorsMiddleware` via `MiddlewarePipeline` around `Router::dispatch()`.
- `CorsMiddleware` short-circuits `OPTIONS` preflight requests with `204` + CORS headers (`Access-Control-Allow-Origin`, `Access-Control-Allow-Methods`, `Access-Control-Allow-Headers`) without bypassing future route authorization.
- For matched routes, `Router::dispatch()` runs **global middleware → group middleware → route-specific middleware → controller handler** in FIFO order (and unwinds responses in LIFO order). Any `MiddlewareInterface` can attach request attributes (`$request->withAttribute(...)`) or short-circuit early.

### 3. Reusable Request Validation (`src/Validators/`)
Controllers and future feature validators (`AbstractValidator` subclasses) use `Validator::validateOrFail($request->body(), $rules)` to enforce rules (`required`, `optional`, `nullable`, `string`, `integer`/`int`, `boolean`/`bool`, `email`, `min:<n>`, `max:<n>`, `in:<v1,v2,...>`, `confirmed`) without silent type coercion of invalid inputs:
```php
$data = Validator::validateOrFail($request->body(), [
    'title' => 'required|string|min:5|max:200',
    'category_id' => 'required|integer|min:1',
    'remark' => 'optional|nullable|string|max:500',
]);
```
Validation failures throw `HttpException::unprocessableEntity()` (`422`) with field-grouped error arrays.

### 4. Request, Response & Centralized Error Handling
- `Request` decodes JSON once in `capture()` (`400` on malformed JSON, `[]` on empty bodies), parses URI/explicit query params, parses `application/x-www-form-urlencoded` and multipart `$_FILES`, normalizes headers, extracts Bearer tokens, and carries immutable `routeParams` and `attributes`.
- All responses share the centralized JSON envelope (`success`, `message`, `data` or `errors`, and `meta.timestamp`). Unexpected exceptions are logged server-side and return sanitized `500 Internal server error.` payloads without exposing stack traces, SQL, or credentials when `APP_DEBUG=false`.

---

## Authentication & Authorization (Milestone 5)

### 1. Authentication Endpoints
| Method | Endpoint | Auth | Behavior |
|---|---|---|---|
| `POST` | `/api/v1/auth/register` | Public | Validates `name`, `email`, `password` + `password_confirmation`; hashes password with `PASSWORD_DEFAULT`; rejects duplicate emails (`409`); rejects non-`REPORTER` role (`403`); creates `REPORTER` only (`201`). |
| `POST` | `/api/v1/auth/login` | Public | Authenticates active, non-deleted `REPORTER`, `ADMIN`, or `TECHNICIAN` via `password_verify()`; hides whether email exists on `401`; rejects inactive/soft-deleted accounts (`403`); issues 15m JWT + 7d refresh token (`200`). |
| `POST` | `/api/v1/auth/refresh` | Public | Validates opaque `refresh_token`, verifies SHA-256 hash in `auth_tokens` with `SELECT ... FOR UPDATE`, revokes the presented token atomically, verifies active/non-deleted user, and issues a new token pair (`200`). |
| `POST` | `/api/v1/auth/logout` | Bearer JWT | Revokes only the current session's `refresh_token` (`200`), keeping other concurrent sessions intact. |

> **Admin Provisioning Reminder:** Admin accounts cannot be created via public registration or API calls. Always provision Admins out-of-band via `C:\xampp\php\php.exe database/seeds/seed_admin.php`.

### 2. JWT & Refresh Token Configuration (`.env`)
Configure the following variables in `.env` (see `.env.example`):
- `JWT_SECRET` (minimum 32 chars for `HS256`; falls back to `AUTH_TOKEN_SECRET` if unset)
- `JWT_ALGORITHM` (`HS256`, `HS384`, or `HS512`; default `HS256`)
- `JWT_ISSUER` (default matches `APP_URL`, `http://campusfix-api.local`)
- `JWT_AUDIENCE` (default `campusfix-client`)
- `JWT_ACCESS_TTL_SECONDS` (default `900` = 15 minutes)
- `REFRESH_TOKEN_TTL_SECONDS` (default `604800` = 7 days)

Opaque refresh tokens (`bin2hex(random_bytes(32))`) are never stored raw in MySQL; only their `SHA-256` digests are stored in `auth_tokens`. Issued JWTs remain valid up to their 15-minute expiry (no JWT blacklist), while every protected endpoint checks current `is_active` and `deleted_at` status in MySQL.

### 3. Authentication & Role Middleware
- [AuthMiddleware](src/Middleware/AuthMiddleware.php) verifies `Authorization: Bearer <jwt>`, validates algorithm, signature, expiry, `iss`/`aud`, loads the user from `users`, enforces `is_active = 1` and `deleted_at IS NULL`, and attaches `auth_user`, `auth_user_id`, and canonical DB `auth_role` to `Request`. Returns `401` on invalid or inactive sessions.
- [RoleMiddleware](src/Middleware/RoleMiddleware.php) accepts one or more canonical roles (`['REPORTER']`, `['ADMIN', 'TECHNICIAN']`), returning `401` if unauthenticated or `403` if the DB-backed `auth_role` lacks permission.

```php
// Example protected route in routes/api.php (added in later feature milestones):
$router->get('/protected', [SomeController::class, 'index'], [
    new AuthMiddleware(),
    new RoleMiddleware(['ADMIN', 'TECHNICIAN']),
]);
```

---

## User Management (Milestone 6 — Admin Only)

All `/api/v1/users` endpoints require a valid Bearer JWT (`AuthMiddleware`) belonging to an active, non-deleted **`ADMIN`** user (`RoleMiddleware(['ADMIN'])`). Unauthenticated requests receive `401`; authenticated `REPORTER` or `TECHNICIAN` callers receive `403`.

### 1. Endpoints
| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/v1/users` | List non-deleted `REPORTER` & `TECHNICIAN` users with `search`/`keyword`, `role` (`REPORTER`\|`TECHNICIAN`), `page`, and `per_page` (1–100, default 20) |
| `POST` | `/api/v1/users` | Create a `REPORTER` or `TECHNICIAN` account (`password_hash(..., PASSWORD_DEFAULT)`); rejects `ADMIN` (`403`), duplicate emails (`409`), and internal fields (`422`) |
| `GET` | `/api/v1/users/{id}` | View sanitized user details (`404` if missing/soft-deleted; `403` for `ADMIN` records) |
| `PATCH` | `/api/v1/users/{id}` | Partially update `name`, `email`, and/or `role` (`REPORTER` ↔ `TECHNICIAN`); rejects `ADMIN` target/role (`403`), duplicate email (`409`), and direct `is_active`/`deleted_at` edits (`422`) |
| `PATCH` | `/api/v1/users/{id}/status` | Enable/disable via `{"is_active": bool}`; disabling atomically sets `is_active = 0` and revokes all user refresh tokens via `AuthTokenModel::revokeAllForUser()`; rejects `ADMIN` (`403`) and soft-deleted targets (`409`) |
| `DELETE` | `/api/v1/users/{id}` | Soft-deletes a `REPORTER` or `TECHNICIAN` atomically inside a transaction (`deleted_at = UTC`, `is_active = 0`, all refresh tokens revoked); preserves row and permanent email reservation (`409` on reuse or repeat delete; `403` for `ADMIN`) |

### 2. Example Requests & Responses

**Create Technician (`POST /api/v1/users`):**
```json
{
  "name": "Sari Technician",
  "email": "sari.tech@umy.ac.id",
  "password": "StrongPassword123",
  "role": "TECHNICIAN"
}
```
Response (`201 Created`):
```json
{
  "success": true,
  "message": "User account created successfully.",
  "data": {
    "user": {
      "id": 12,
      "name": "Sari Technician",
      "email": "sari.tech@umy.ac.id",
      "role": "TECHNICIAN",
      "is_active": true,
      "created_at": "2026-12-14 05:20:00",
      "updated_at": "2026-12-14 05:20:00"
    }
  },
  "meta": {
    "timestamp": "2026-12-14T05:20:00+00:00"
  }
}
```

**List & Filter Users (`GET /api/v1/users?search=sari&role=TECHNICIAN&page=1&per_page=20`):**
```json
{
  "success": true,
  "message": "Users retrieved successfully.",
  "data": [
    {
      "id": 12,
      "name": "Sari Technician",
      "email": "sari.tech@umy.ac.id",
      "role": "TECHNICIAN",
      "is_active": true,
      "created_at": "2026-12-14 05:20:00",
      "updated_at": "2026-12-14 05:20:00"
    }
  ],
  "meta": {
    "timestamp": "2026-12-14T05:20:01+00:00",
    "pagination": {
      "page": 1,
      "per_page": 20,
      "total": 1,
      "total_pages": 1
    }
  }
}
```

**Disable Account (`PATCH /api/v1/users/12/status`):**
```json
{ "is_active": false }
```

---

## Predefined Complaint Categories

- **`GET /api/v1/categories`** — Accessible to all authenticated active roles (`REPORTER`, `ADMIN`, `TECHNICIAN`; returns `401` if unauthenticated).
- Queries `complaint_categories` ordered deterministically by `id ASC` and returns `id`, `name`, and `description` for the 6 predefined seeded categories.
- Read-only in v1.0 (`POST`/`PATCH`/`PUT`/`DELETE` return `405`, preserving `ON DELETE RESTRICT`).

---

## Complaint Management

### 1. Endpoints
| Method | Endpoint | Roles | Behavior |
|---|---|---|---|
| `GET` | `/api/v1/complaints` | `REPORTER`, `ADMIN` | `REPORTER` sees only own submitted complaints; `ADMIN` sees all; supports combined `AND` filtering (`search`/`keyword`, `status`, `category_id`) and pagination (`page`, `per_page`). |
| `POST` | `/api/v1/complaints` | `REPORTER`, `ADMIN` | `REPORTER` sets `reporter_id = authUserId, created_by_admin_id = NULL`; `ADMIN` sets `reporter_id = NULL, created_by_admin_id = authUserId` (XOR preserved). Validates `category_id`, `title`, `description`, `location`, optional JPEG/PNG/WebP photo (≤ 5 MB, actual image check via `finfo` + `getimagesize`), starts as `UNDER_REVIEW`, records initial `complaint_status_history`, and notifies active Admins. |
| `GET` | `/api/v1/complaints/{id}` | `REPORTER`, `ADMIN`, `TECHNICIAN` | Returns complaint details, category, assignment info, and completion reports (own only for `REPORTER`, currently assigned only for `TECHNICIAN`, all for `ADMIN`). Never leaks server `photo_path`. |
| `PATCH` | `/api/v1/complaints/{id}` | `ADMIN` | Updates permitted fields (`category_id`, `title`, `description`, `location`) without altering status history. |
| `DELETE` | `/api/v1/complaints/{id}` | `ADMIN` | Hard-deletes complaint inside transaction (cascading dependent records) and removes unreferenced uploaded images from private storage. |

---

## Technician Assignment & Tasks

- **`POST /api/v1/complaints/{id}/assign` (`ADMIN`):** Assigns or reassigns an active, non-deleted `TECHNICIAN` inside a database transaction (`FOR UPDATE`). Enforces `ASSIGNMENTS.complaint_id` uniqueness by inserting on first assignment and updating the same row in place on reassignment, transitioning `UNDER_REVIEW` → `ASSIGNED_IN_PROGRESS` (logging status history and notifying the associated Reporter if non-null), notifying the newly assigned Technician, and notifying the previously assigned Technician when reassigned. Rejects terminal (`COMPLETED`/`CLOSED`) complaints (`409`) and ineligible users (`422`).
- **`GET /api/v1/technician/tasks` (`TECHNICIAN`):** Lists paginated active `ASSIGNED_IN_PROGRESS` tasks assigned strictly to the authenticated Technician (including category and complaint metadata, plus optional `search`/`keyword` filtering without category filters), excluding reassigned, `COMPLETED`, and `CLOSED` complaints.

---

## Completion Reports, Status Transitions, History & Private Image Serving

| Method | Endpoint | Access | Behavior |
|---|---|---|---|
| `POST` | `/api/v1/complaints/{id}/completion-report` | `TECHNICIAN` (assigned) | Submits mandatory `remark` and mandatory JPEG/PNG/WebP `photo` (≤ 5 MB) while `ASSIGNED_IN_PROGRESS`; preserves historical reports, notifies active Admins, and keeps complaint status `ASSIGNED_IN_PROGRESS` (auto-cleans file on DB error). |
| `GET` | `/api/v1/complaints/{id}/completion-reports` | `REPORTER`, `ADMIN`, `TECHNICIAN` | Returns chronological completion report history enforcing role ownership/assignment rules without exposing server file paths. |
| `POST` | `/api/v1/complaints/{id}/rework` | `ADMIN` | Requires non-empty `remark`; marks latest `PENDING` report `REWORK_REQUESTED` with `reviewed_by_admin_id` & `reviewed_at`; keeps complaint `ASSIGNED_IN_PROGRESS` (no status history row) and notifies assigned Technician. |
| `PATCH` | `/api/v1/complaints/{id}/status` | `ADMIN` | Transitions to `COMPLETED` (from `ASSIGNED_IN_PROGRESS` with a `PENDING` report, approving it) or `CLOSED` (from `UNDER_REVIEW` or `ASSIGNED_IN_PROGRESS`, mandatory `remark`), logs `complaint_status_history`, notifies Reporter if non-null, and blocks reopening terminal states (`409`). |
| `GET` | `/api/v1/complaints/{id}/history` | `REPORTER`, `ADMIN`, `TECHNICIAN` | Returns chronological immutable status history for authorized callers. |
| `GET` | `/api/v1/complaints/{id}/photo` | `REPORTER`, `ADMIN`, `TECHNICIAN` | Streams stored private complaint photo via `Response::binary()` (`X-Content-Type-Options: nosniff`, traversal-safe, role/ownership scoped). |
| `GET` | `/api/v1/completion-reports/{id}/photo` | `REPORTER`, `ADMIN`, `TECHNICIAN` | Streams stored private completion report photo via `Response::binary()` under complaint authorization. |

---

## Notifications & Role-Specific Dashboards

### 1. Notifications
- **`GET /api/v1/notifications`** (All authenticated roles): Returns paginated notifications scoped to the authenticated user (`ORDER BY created_at DESC, id DESC`), with `meta.pagination` and `meta.unread_count`. No push notifications or background polling in v1.0.
- **`PATCH /api/v1/notifications/{id}/read`** (All authenticated roles): Idempotently marks an owned notification read (`is_read = true`, `read_at` UTC preserved on repeated calls). Returns `404` for missing or non-owned notifications without disclosing existence.
- **Automated Event Triggers:** New complaint → all active Admins; Assignment/Reassignment → newly assigned Technician + previously assigned Technician on reassignment; Completion report → all active Admins; Rework request → currently assigned Technician; Status changes → associated Reporter (skipped when `reporter_id` is `NULL`).

### 2. Role-Specific Dashboards
- **`GET /api/v1/dashboard`** (All authenticated roles): Uses aggregate SQL queries (`COUNT`, `SUM(CASE WHEN ...)`) strictly scoped to the authenticated user's canonical role:
  - **`REPORTER`:** Own complaint counts (`total`, `under_review`, `assigned_in_progress`, `completed`, `closed`) + `recent_complaints` (up to 5).
  - **`ADMIN`:** System-wide complaint counts by status, eligible user counts (`total_eligible_users`, `reporters`, `technicians`, `active_users` excluding `ADMIN` and soft-deleted accounts), + `recent_complaints` (up to 5).
  - **`TECHNICIAN`:** Assigned task counts (`active_assigned_tasks`, `completed_tasks`, `closed_tasks`), completion report counts (`total_reports_submitted`, `pending_reports`, `approved_reports`, `rework_requested`), + `recent_tasks` (up to 5 active `ASSIGNED_IN_PROGRESS` tasks).

---

## Weekly Development Progress

Development began on **December 1, 2026** and progressed across **3 seven-day weeks** (**65 commits** through **December 18, 2026**):

### Week 1 (Dec 1 – Dec 7, 2026 — 17 commits)
- **Milestones 1 & 2 — Repository Setup & PHP Foundation (Dec 1):**
  - Initialized repository structure, `.gitignore`, `.env.example`, modular placeholder directories, initial XAMPP documentation, and `docs/ROADMAP.md`; committed pre-existing PlantUML diagrams and ERD.
  - Configured Composer PSR-4 autoloading (`App\`) with `vlucas/phpdotenv`, environment/config loader (`Env`, `Config`, `config/app.php`), centralized `Request`, `Response`, `HttpException`, `Logger`, and `ErrorHandler`, Apache `public/.htaccess` rewrite rules, front controller (`public/index.php`), and `GET /api/v1/health`, verified by `tests/Milestone2FoundationTest.php` (33 assertions).
- **SRS & System Design Alignment (Dec 3–5):**
  - Populated completion report and notification sequence diagrams (`3_`, `7_`) and added sequence diagrams `8_` through `12_` for full use-case coverage.
  - Consolidated requirements into `docs/CAMPUSFIX_SRS_BASELINE.md` (predefined categories, `OI-01`–`OI-08`, `INC-01` external Admin provisioning), finalized the 8-table ERD with constraints and complaint creator XOR rule, and reconciled the Class Diagram with SRS v2.0.

### Week 2 (Dec 8 – Dec 14, 2026 — 24 commits)
- **Milestone 3 — Database Schema, Connection & Seeders (Dec 8):**
  - Implemented reusable MySQL PDO connection manager and transaction helper (`src/Utils/Database.php`), 10 deterministic migrations (`001`–`010`) covering all 8 SRS tables plus MariaDB creator XOR triggers (`009`–`010`), `MigrationRunner` + CLI (`database/migrate.php`), idempotent 6-category seeder (`CategorySeeder`), out-of-band Admin CLI seeder (`AdminSeeder`), and `tests/Milestone3DatabaseTest.php` (122 assertions).
- **Milestone 4 — Modular Routing, Middleware & Validation (Dec 11):**
  - Built lightweight `Router` (`routes/api.php`), `MiddlewarePipeline` + `CorsMiddleware`, reusable `Validator` / `AbstractValidator`, integrated `Application` dispatch, and `tests/Milestone4RoutingValidationTest.php` (50 assertions).
- **Milestone 5 — Authentication & Authorization (Dec 13):**
  - Installed `firebase/php-jwt` (`JwtService`), implemented `UserModel`, `AuthTokenModel`, `AuthService`, and `AuthController` (`/api/v1/auth/register`, `/login`, `/refresh`, `/logout`) with 15-minute JWT access tokens, 7-day hashed refresh tokens, `FOR UPDATE` refresh rotation, and single-session logout.
  - Added `AuthMiddleware` and `RoleMiddleware` enforcing canonical DB roles and active status, plus `tests/Milestone5AuthenticationTest.php` (71 assertions).
- **Milestone 6 — Admin User Management (Dec 14):**
  - Implemented Admin-only `/api/v1/users` management (`UserModel`, `UserService`, `UserController`) supporting paginated search/filter, `REPORTER`/`TECHNICIAN` creation, profile edits & role switching, account disable/reactivate with atomic token revocation, soft deletion with permanent email reservation, and `tests/Milestone6UserManagementTest.php` (90 assertions).

### Week 3 (Dec 15 – Dec 18, 2026 — 24 commits)
- **Milestones 7 & 8 — Categories & Core Complaint Management (Dec 15):**
  - Added read-only authenticated `GET /api/v1/categories` (`CategoryModel`, `CategoryController`) and `tests/Milestone7CategoriesTest.php` (20 assertions).
  - Built private upload validation/storage (`ImageStorage`), complaint models (`ComplaintModel`, `ComplaintStatusHistoryModel`, `CompletionReportModel`, `NotificationModel`), `ComplaintService`, and `/api/v1/complaints` endpoints (Reporter submission/tracking, Admin null-reporter creation, Edit, cascading hard-delete with photo cleanup, combined `AND` filtering) verified by `tests/Milestone8ComplaintManagementTest.php` (38 assertions).
- **Milestones 9, 10 & 11/12 Core — Assignments, Completion Workflow, Notifications & Dashboards (Dec 16):**
  - Implemented single-record Technician assignment/reassignment (`POST /api/v1/complaints/{id}/assign`) and isolated active task listing (`GET /api/v1/technician/tasks`) with `tests/Milestone9AssignmentTest.php` (33 assertions).
  - Added authenticated binary image streaming (`Response::binary()`), Technician completion report upload, Admin rework request, `COMPLETED`/`CLOSED` status transitions, immutable status history (`CompletionWorkflowService`, `CompletionWorkflowController`), and `tests/Milestone10CompletionWorkflowTest.php` (52 assertions).
  - Implemented database-backed notification endpoints (`GET /api/v1/notifications`, `PATCH /api/v1/notifications/{id}/read`) and role-scoped dashboards (`GET /api/v1/dashboard`).
- **Milestones 11/12 Verification & Milestone 13 — Final Security Audit & Apache E2E (Dec 18):**
  - Verified notifications and dashboards with `tests/Milestone11NotificationsDashboardTest.php` (32 assertions).
  - Applied final security and SRS hardening (`ErrorHandler` debug path concealment, default `X-Content-Type-Options`/`X-Frame-Options` headers, `.htaccess` dotfile blocking, per-algorithm JWT key minimums, and FR-022 Technician keyword search), verified via `tests/Milestone13SecurityAuditTest.php` (31 assertions) and real Apache 2.4.71 HTTP smoke tests in `tests/Milestone13ApacheHttpSmokeTest.php` (56 assertions; 628 total M2–M13 assertions passing).
  - Published [Final SRS Compliance & Security Audit](docs/CampusFix_Final_Compliance_Audit.md) and finalized XAMPP/Apache setup instructions.

---

## Design Documentation & Roadmap

- [SRS Baseline Specification](docs/CAMPUSFIX_SRS_BASELINE.md)
- [Final SRS Compliance & Security Audit](docs/CampusFix_Final_Compliance_Audit.md)
- [Development Roadmap & Commit Log](docs/ROADMAP.md)
- [Entity Relationship Diagram](docs/erd.md)
- [System Architecture Diagram](docs/CampusFix_Architecture.puml)
- [Class Diagram](docs/CampusFix_Class_Diagram.puml)
- [Complaint Lifecycle Diagram](docs/CampusFix_Complaint_Lifecycle.puml)
- [Use Case Diagram](docs/usecase.puml)
