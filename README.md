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
1. **Reporter** — Publicly registers an account, submits facility complaints (with manually entered location and optional photo), views their own complaints, and receives status notifications.
2. **Admin** — Manages Reporter and Technician accounts (creation, editing, role changes between Reporter and Technician, disabling/reactivating, soft deletion), holds full CRUDS access over complaints, assigns/reassigns active Technicians, reviews completion reports, updates complaint statuses, and views admin dashboards.
3. **Technician** — Views only their currently assigned active tasks, submits completion reports (mandatory photo + mandatory remark), and receives assignment notifications.

### Complaint Lifecycle
- **Statuses:** `Under Review`, `Assigned - In Progress`, `Completed`, `Closed`
- **Allowed Transitions:**
  - `Under Review` → `Assigned - In Progress`
  - `Under Review` → `Closed` (requires Admin remark)
  - `Assigned - In Progress` → `Completed`
  - `Assigned - In Progress` → `Closed` (requires Admin remark)
- `Completed` and `Closed` are terminal states. Submitting a completion report does not automatically change the complaint status; an Admin must review and decide the outcome.

---

## Local XAMPP Setup Instructions

### Prerequisites
- [XAMPP](https://www.apachefriends.org/) with Apache, MySQL, and PHP (verified with XAMPP PHP 8.5.13 at `C:\xampp\php\php.exe`)
- [Git](https://git-scm.com/)
- [Composer](https://getcomposer.org/) (optional for dependency installation if/when `composer.json` is added)

> **Note for Windows CLI users:** If `php` is not in your global `PATH`, invoke XAMPP's PHP binary directly via `C:\xampp\php\php.exe` (or add `C:\xampp\php` to your system `PATH`).

### 1. Clone the Repository
```bash
git clone https://github.com/sazconf/0253_API_CampusFix.git
cd 0253_API_CampusFix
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

### 4. Configure Apache (Point Document Root to `public/`)
Configure either a VirtualHost or an Alias in XAMPP (`C:\xampp\apache\conf\extra\httpd-vhosts.conf`):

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

*(Alternatively, create an `Alias /campusfix-api "C:/Playground/PAMfinal/API_CampusFix/public"` in Apache's `httpd.conf` so the API is reachable at `http://localhost/campusfix-api`.)*

Restart Apache after updating configuration.

---

## Design Documentation & Roadmap

- [Development Roadmap & Commit Log](docs/ROADMAP.md)
- [Entity Relationship Diagram](docs/erd.md)
- [System Architecture Diagram](docs/CampusFix_Architecture.puml)
- [Class Diagram](docs/CampusFix_Class_Diagram.puml)
- [Complaint Lifecycle Diagram](docs/CampusFix_Complaint_Lifecycle.puml)
- [Use Case Diagram](docs/usecase.puml)
