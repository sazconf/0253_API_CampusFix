# CampusFix Entity Relationship Diagram

```mermaid
erDiagram
    USERS {
        int id PK
        varchar_150 name "NOT NULL"
        varchar_191 email UK "NOT NULL"
        string password_hash
        string role
        boolean is_active
        datetime deleted_at
        datetime created_at
        datetime updated_at
    }

    AUTH_TOKENS {
        int id PK
        int user_id FK
        string token_hash UK
        datetime expires_at
        datetime revoked_at
        datetime created_at
    }

    COMPLAINT_CATEGORIES {
        int id PK
        varchar_100 name UK "NOT NULL"
        varchar_255 description "NOT NULL"
        timestamp created_at "NOT NULL"
    }

    COMPLAINTS {
        int id PK
        int reporter_id FK
        int created_by_admin_id FK
        int category_id FK
        varchar_200 title "NOT NULL"
        text description
        varchar_200 location "NOT NULL"
        string photo_path
        string status
        text admin_closure_remark
        datetime created_at
        datetime updated_at
    }

    ASSIGNMENTS {
        int id PK
        int complaint_id FK
        int technician_id FK
        int assigned_by_admin_id FK
        datetime assigned_at
        datetime ended_at
        boolean is_active
    }

    COMPLETION_REPORTS {
        int id PK
        int complaint_id FK
        int technician_id FK
        string photo_path
        text remark
        datetime submitted_at
        varchar_20 review_status "NOT NULL DEFAULT 'PENDING'"
        text admin_review_remark "NULL"
        int reviewed_by_admin_id FK "NULL"
        datetime reviewed_at "NULL"
    }

    NOTIFICATIONS {
        int id PK
        int user_id FK
        int complaint_id FK
        varchar_150 title "NOT NULL"
        text message
        boolean is_read
        datetime read_at
        datetime created_at
    }

    COMPLAINT_STATUS_HISTORY {
        int id PK
        int complaint_id FK
        int changed_by_user_id FK
        string previous_status
        string new_status
        text remark
        datetime changed_at
    }

    USERS ||--o{ AUTH_TOKENS : holds
    USERS |o--o{ COMPLAINTS : reports
    USERS |o--o{ COMPLAINTS : creates_as_admin
    USERS ||--o{ ASSIGNMENTS : receives
    USERS ||--o{ ASSIGNMENTS : assigns
    USERS ||--o{ COMPLETION_REPORTS : submits
    USERS |o--o{ COMPLETION_REPORTS : reviews
    USERS ||--o{ NOTIFICATIONS : receives
    USERS ||--o{ COMPLAINT_STATUS_HISTORY : changes

    COMPLAINT_CATEGORIES ||--o{ COMPLAINTS : categorizes
    COMPLAINTS ||--o{ ASSIGNMENTS : has
    COMPLAINTS ||--o{ COMPLETION_REPORTS : has
    COMPLAINTS |o--o{ NOTIFICATIONS : generates
    COMPLAINTS ||--o{ COMPLAINT_STATUS_HISTORY : records
```

## Predefined Complaint Categories (Seeded in v1.0)

`COMPLAINT_CATEGORIES` is populated via database seeding with six fixed categories (no category-management UI/API in v1.0):

1. **Electrical Problems** — Lights, switches, power outlets and electrical installations.
2. **Plumbing & Water** — Leaking pipes, faucets, toilets, drainage and water supply.
3. **Furniture & Fixtures** — Desks, chairs, doors, windows, cabinets and other fixtures.
4. **Building & Structural** — Walls, ceilings, floors, roofs and structural damage.
5. **Cleaning & Sanitation** — Dirty facilities, waste disposal and restroom cleanliness.
6. **IT & Network** — Campus Wi-Fi, network connections, projectors and shared IT equipment.

> **COMPLAINT_CATEGORIES Physical Schema (Approved v1.0):**
> - `id`: Primary Key
> - `name`: `VARCHAR(100)`, `UNIQUE`, `NOT NULL`
> - `description`: `VARCHAR(255)`, `NOT NULL`
> - `created_at`: `NOT NULL` timestamp (no `updated_at` column)
> - `COMPLAINTS.category_id`: `NOT NULL` Foreign Key referencing `COMPLAINT_CATEGORIES.id` with `ON DELETE RESTRICT` (mandatory for both Reporter-created and Admin-created complaints; category records cannot be deleted while referenced).
> - Categories remain predefined and cannot be managed through the application UI in v1.0.
>
> **Approved v1.0 Database Constraints, Canonical Values & Deletion Policies:**
> - **Canonical `USERS.role` values:** `REPORTER`, `ADMIN`, `TECHNICIAN`
> - **Canonical `COMPLAINTS.status` values:** `UNDER_REVIEW`, `ASSIGNED_IN_PROGRESS`, `COMPLETED`, `CLOSED`
> - **Canonical `COMPLETION_REPORTS.review_status` values:** `PENDING` (default), `APPROVED`, `REWORK_REQUESTED`
> - **Finalized Column Lengths:** `USERS.name` `VARCHAR(150)`, `USERS.email` `VARCHAR(191)` (`UNIQUE` permanently reserved; no email reuse after soft deletion), `COMPLAINTS.title` `VARCHAR(200)`, `COMPLAINTS.location` `VARCHAR(200)`, `NOTIFICATIONS.title` `VARCHAR(150)`.
> - **Foreign Key `ON DELETE` rules:**
>   - `COMPLAINT_CATEGORIES` → `COMPLAINTS.category_id`: `RESTRICT`
>   - `USERS` (Reporter) → `COMPLAINTS.reporter_id`: `SET NULL`
>   - `USERS` (Admin creator) → `COMPLAINTS.created_by_admin_id`: `RESTRICT`
>   - `USERS` → `ASSIGNMENTS` (`technician_id`, `assigned_by_admin_id`): `RESTRICT`
>   - `USERS` → `COMPLETION_REPORTS` (`technician_id`, `reviewed_by_admin_id`): `RESTRICT`
>   - `USERS` → `COMPLAINT_STATUS_HISTORY.changed_by_user_id`: `RESTRICT`
>   - `COMPLAINTS` → `ASSIGNMENTS.complaint_id`: `CASCADE`
>   - `COMPLAINTS` → `COMPLETION_REPORTS.complaint_id`: `CASCADE`
>   - `COMPLAINTS` → `COMPLAINT_STATUS_HISTORY.complaint_id`: `CASCADE`
>   - `COMPLAINTS` → `NOTIFICATIONS.complaint_id`: `CASCADE`
>   - `USERS` → `NOTIFICATIONS.user_id`: `CASCADE`
>   - `USERS` → `AUTH_TOKENS.user_id`: `CASCADE`
> - **Lifecycle, Concurrency & Cleanup Rules:** Users are soft-deleted (`deleted_at` timestamp; email remains permanently reserved). Complaints are hard-deleted by Admin after confirmation, cascading dependent records and removing complaint-linked image files. Assignment and reassignment operations use database transactions and locking/validation to enforce at most one active assignment per complaint.
> - **Authentication Tokens (`AUTH_TOKENS`):** Stores hashed 7-day opaque refresh tokens (`token_hash` unique), expiration, and `revoked_at` (supports multiple active sessions, refresh rotation, logout revocation, and deactivation revocation).
> - **Notifications (`NOTIFICATIONS`):** Includes nullable `read_at` timestamp (`is_read` boolean + `read_at`).
> - **Indexes Required:** Index all foreign keys, `COMPLAINTS.status`, `COMPLAINTS.category_id`, `COMPLAINTS.reporter_id`, and frequently searched fields (see `docs/CAMPUSFIX_SRS_BASELINE.md` Data Dictionary).