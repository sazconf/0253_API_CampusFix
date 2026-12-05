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
│   ├── migrations/             # SQL schema migration scripts
│   └── seeds/                  # Initial/development seed scripts
├── docs/                       # System architecture, ERD, sequence diagrams, wireframes, & roadmap
│   ├── ROADMAP.md              # 13-milestone development checklist & commit log
│   ├── erd.md                  # Entity Relationship Diagram
│   ├── sequence/               # PlantUML sequence diagrams
│   └── wireframes/             # PlantUML UI wireframes
├── public/                     # Web server document root (front controller & .htaccess)
├── routes/                     # API route definitions
├── src/
│   ├── Controllers/            # HTTP request/response handlers
│   ├── Middleware/             # Authentication, role authorization, CORS
│   ├── Models/                 # PDO-based data access layer
│   ├── Services/               # Business rules & transaction orchestration
│   ├── Utils/                  # Helpers (response formatter, file uploads, logger)
│   └── Validators/             # Input & file validation rules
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
- [XAMPP](https://www.apachefriends.org/) with Apache, MySQL, and PHP (verified with XAMPP PHP 8.5.13 at `C:\xampp\php\php.exe`)
- [Git](https://git-scm.com/)
- [Composer](https://getcomposer.org/) (used for PSR-4 autoloading and `vlucas/phpdotenv`)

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
Update `.env` with a strong random `AUTH_TOKEN_SECRET` and your local MySQL credentials (`DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`). Never commit `.env` to Git.

### 3. Create the MySQL Database
1. Start **Apache** and **MySQL** from the XAMPP Control Panel.
2. Open phpMyAdmin (`http://localhost/phpmyadmin`) or the MySQL CLI.
3. Create the database matching `DB_DATABASE` in `.env` (default: `campusfix_db`) with `utf8mb4_unicode_ci` collation:
   ```sql
   CREATE DATABASE campusfix_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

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

---

## Design Documentation & Roadmap

- [SRS Baseline Specification](docs/CAMPUSFIX_SRS_BASELINE.md)
- [Development Roadmap & Commit Log](docs/ROADMAP.md)
- [Entity Relationship Diagram](docs/erd.md)
- [System Architecture Diagram](docs/CampusFix_Architecture.puml)
- [Class Diagram](docs/CampusFix_Class_Diagram.puml)
- [Complaint Lifecycle Diagram](docs/CampusFix_Complaint_Lifecycle.puml)
- [Use Case Diagram](docs/usecase.puml)
