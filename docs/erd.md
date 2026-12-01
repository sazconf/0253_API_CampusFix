# CampusFix Entity Relationship Diagram

```mermaid
erDiagram
    USERS {
        int id PK
        string name
        string email UK
        string password_hash
        string role
        boolean is_active
        datetime deleted_at
        datetime created_at
        datetime updated_at
    }

    COMPLAINTS {
        int id PK
        int reporter_id FK
        int created_by_admin_id FK
        string title
        text description
        string location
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
    }

    NOTIFICATIONS {
        int id PK
        int user_id FK
        int complaint_id FK
        string title
        text message
        boolean is_read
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

    USERS ||--o{ COMPLAINTS : reports
    USERS ||--o{ COMPLAINTS : creates_as_admin
    USERS ||--o{ ASSIGNMENTS : receives
    USERS ||--o{ ASSIGNMENTS : assigns
    USERS ||--o{ COMPLETION_REPORTS : submits
    USERS ||--o{ NOTIFICATIONS : receives
    USERS ||--o{ COMPLAINT_STATUS_HISTORY : changes

    COMPLAINTS ||--o{ ASSIGNMENTS : has
    COMPLAINTS ||--o{ COMPLETION_REPORTS : has
    COMPLAINTS ||--o{ NOTIFICATIONS : generates
    COMPLAINTS ||--o{ COMPLAINT_STATUS_HISTORY : records
```