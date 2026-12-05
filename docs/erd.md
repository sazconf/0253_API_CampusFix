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
        datetime deleted_at "NULL"
        datetime created_at
        datetime updated_at
    }

    AUTH_TOKENS {
        int id PK
        int user_id FK "NOT NULL"
        string token_hash UK "NOT NULL"
        datetime expires_at "NOT NULL"
        datetime revoked_at "NULL"
        datetime created_at "NOT NULL"
    }

    COMPLAINT_CATEGORIES {
        int id PK
        varchar_100 name UK "NOT NULL"
        varchar_255 description "NOT NULL"
        timestamp created_at "NOT NULL"
    }

    COMPLAINTS {
        int id PK
        int reporter_id FK "NULL"
        int created_by_admin_id FK "NULL"
        int category_id FK "NOT NULL"
        varchar_200 title "NOT NULL"
        text description "NOT NULL"
        varchar_200 location "NOT NULL"
        string photo_path "NULL"
        string status "NOT NULL"
        text admin_closure_remark "NULL"
        datetime created_at "NOT NULL"
        datetime updated_at "NOT NULL"
    }

    ASSIGNMENTS {
        int id PK
        int complaint_id FK, UK "NOT NULL"
        int technician_id FK "NOT NULL"
        int assigned_by_admin_id FK "NOT NULL"
        datetime assigned_at "NOT NULL"
    }

    COMPLETION_REPORTS {
        int id PK
        int complaint_id FK "NOT NULL"
        int technician_id FK "NOT NULL"
        string photo_path "NOT NULL"
        text remark "NOT NULL"
        datetime submitted_at "NOT NULL"
        varchar_20 review_status "NOT NULL, DEFAULT 'PENDING'"
        text review_remark "NULL"
        int reviewed_by_admin_id FK "NULL"
        datetime reviewed_at "NULL"
    }

    NOTIFICATIONS {
        int id PK
        int user_id FK "NOT NULL"
        int complaint_id FK "NULL"
        varchar_150 title "NOT NULL"
        text message "NOT NULL"
        boolean is_read "NOT NULL"
        datetime read_at "NULL"
        datetime created_at "NOT NULL"
    }

    COMPLAINT_STATUS_HISTORY {
        int id PK
        int complaint_id FK "NOT NULL"
        int changed_by_user_id FK "NOT NULL"
        string old_status "NULL"
        string new_status "NOT NULL"
        text remark "NULL"
        datetime created_at "NOT NULL"
    }

    USERS ||--o{ AUTH_TOKENS : holds_tokens
    USERS |o--o{ COMPLAINTS : reports_complaint
    USERS |o--o{ COMPLAINTS : creates_complaint_as_admin
    COMPLAINT_CATEGORIES ||--o{ COMPLAINTS : categorizes
    USERS ||--o{ ASSIGNMENTS : assigned_as_technician
    USERS ||--o{ ASSIGNMENTS : assigns_technician
    COMPLAINTS ||--o| ASSIGNMENTS : has_assignment
    USERS ||--o{ COMPLETION_REPORTS : submits_report
    USERS |o--o{ COMPLETION_REPORTS : reviews_report
    COMPLAINTS ||--o{ COMPLETION_REPORTS : has_completion_reports
    USERS ||--o{ NOTIFICATIONS : receives_notifications
    COMPLAINTS |o--o{ NOTIFICATIONS : generates_notifications
    USERS ||--o{ COMPLAINT_STATUS_HISTORY : changes_status
    COMPLAINTS ||--o{ COMPLAINT_STATUS_HISTORY : records_status_history
```

## Modeling Scope

- Covers the eight server-side MySQL entities for CampusFix v1.0 (`USERS`, `AUTH_TOKENS`, `COMPLAINT_CATEGORIES`, `COMPLAINTS`, `ASSIGNMENTS`, `COMPLETION_REPORTS`, `NOTIFICATIONS`, `COMPLAINT_STATUS_HISTORY`).
- `ComplaintDraft` is intentionally excluded because it resides in Android local SQLite storage, not in the MySQL database.

## Predefined Complaint Categories (Seeded in v1.0)

`COMPLAINT_CATEGORIES` is populated via database seeding with six fixed categories (no category-management UI or API in v1.0):

1. **Electrical Problems** — Lights, switches, power outlets and electrical installations.
2. **Plumbing & Water** — Leaking pipes, faucets, toilets, drainage and water supply.
3. **Furniture & Fixtures** — Desks, chairs, doors, windows, cabinets and other fixtures.
4. **Building & Structural** — Walls, ceilings, floors, roofs and structural damage.
5. **Cleaning & Sanitation** — Dirty facilities, waste disposal and restroom cleanliness.
6. **IT & Network** — Campus Wi-Fi, network connections, projectors and shared IT equipment.

## Canonical Values

- **`USERS.role`:** `REPORTER`, `ADMIN`, `TECHNICIAN`
- **`COMPLAINTS.status`:** `UNDER_REVIEW`, `ASSIGNED_IN_PROGRESS`, `COMPLETED`, `CLOSED`
- **`COMPLETION_REPORTS.review_status`:** `PENDING` (default), `APPROVED`, `REWORK_REQUESTED`

## Key, Uniqueness, and Foreign Key Deletion Constraints

- **Uniqueness & Reservation Rules:**
  - `USERS.email` is `UNIQUE` and remains permanently reserved after soft deletion (`deleted_at` set; no email reuse).
  - `AUTH_TOKENS.token_hash` is `UNIQUE`.
  - `COMPLAINT_CATEGORIES.name` is `UNIQUE`.
  - `ASSIGNMENTS.complaint_id` is `UNIQUE`, enforcing at most one assignment record per complaint (`COMPLAINTS 1 → 0..1 ASSIGNMENTS`).
- **Complaint Creator Constraint (`COMPLAINTS`):**
  - `reporter_id` and `created_by_admin_id` remain individually nullable at the column level (`"NULL"`), but must be mutually exclusive.
  - Exactly one of these two fields must contain a value for every complaint.
  - Both fields must never be `NULL`.
  - Both fields must never be populated simultaneously.
  - If `reporter_id` is populated, the complaint was submitted by a Reporter.
  - If `created_by_admin_id` is populated, the complaint was created by an Admin.
  - XOR constraint: `(reporter_id IS NOT NULL AND created_by_admin_id IS NULL) OR (reporter_id IS NULL AND created_by_admin_id IS NOT NULL)`.
  - Enforced through a database `CHECK` constraint where supported and/or server-side validation.
- **Foreign Key `ON DELETE` Rules:**
  - `COMPLAINT_CATEGORIES.id` → `COMPLAINTS.category_id` (`NOT NULL`): `ON DELETE RESTRICT`
  - `USERS.id` → `COMPLAINTS.reporter_id` (`NULL`): `ON DELETE SET NULL`
  - `USERS.id` → `COMPLAINTS.created_by_admin_id` (`NULL`): `ON DELETE RESTRICT`
  - `USERS.id` → `ASSIGNMENTS.technician_id` (`NOT NULL`): `ON DELETE RESTRICT`
  - `USERS.id` → `ASSIGNMENTS.assigned_by_admin_id` (`NOT NULL`): `ON DELETE RESTRICT`
  - `USERS.id` → `COMPLETION_REPORTS.technician_id` (`NOT NULL`): `ON DELETE RESTRICT`
  - `USERS.id` → `COMPLETION_REPORTS.reviewed_by_admin_id` (`NULL`): `ON DELETE RESTRICT`
  - `USERS.id` → `COMPLAINT_STATUS_HISTORY.changed_by_user_id` (`NOT NULL`): `ON DELETE RESTRICT`
  - `COMPLAINTS.id` → `ASSIGNMENTS.complaint_id` (`NOT NULL`, `UNIQUE`): `ON DELETE CASCADE`
  - `COMPLAINTS.id` → `COMPLETION_REPORTS.complaint_id` (`NOT NULL`): `ON DELETE CASCADE`
  - `COMPLAINTS.id` → `COMPLAINT_STATUS_HISTORY.complaint_id` (`NOT NULL`): `ON DELETE CASCADE`
  - `COMPLAINTS.id` → `NOTIFICATIONS.complaint_id` (`NULL`): `ON DELETE CASCADE`
  - `USERS.id` → `NOTIFICATIONS.user_id` (`NOT NULL`): `ON DELETE CASCADE`
  - `USERS.id` → `AUTH_TOKENS.user_id`: `ON DELETE CASCADE`
- **Lifecycle Summary:**
  - Users are soft-deleted (`deleted_at`); audit and creator references remain protected by `ON DELETE RESTRICT` (except `COMPLAINTS.reporter_id`, which uses `ON DELETE SET NULL`).
  - Complaints are hard-deleted by Admin after confirmation, cascading dependent records in `ASSIGNMENTS`, `COMPLETION_REPORTS`, `COMPLAINT_STATUS_HISTORY`, and `NOTIFICATIONS` and removing complaint-linked image files.
