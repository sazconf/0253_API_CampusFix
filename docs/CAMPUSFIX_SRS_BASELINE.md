# CampusFix v1.0 — Software Requirements Specification (SRS) Baseline

> **Document Status:** Authoritative Pre-SRS Consolidation Baseline (Pending Project-Owner Review)
>
> **Target Institution:** Universitas Muhammadiyah Yogyakarta (UMY)
>
> **Version:** 1.0 Baseline
>
> **Date:** 2026-12-04

---

## Document Conventions & Classification Tags

Throughout this baseline document, every requirement and technical statement is explicitly classified to prevent assumptions from being treated as finalized specifications:

- **`[Approved]`** — Explicitly approved by the project owner / requirements specification for CampusFix v1.0.
- **`[Implementation Decision]`** — Architectural or engineering decision established in the project stack or Milestone 1–2 repository foundation.
- **`[Proposed Test Target]`** — Quantitative nonfunctional target proposed for v1.0 verification (not a measured benchmark).
- **`[Assumption]`** — Reasonable operational assumption requiring confirmation if scope changes.
- **`[Unresolved]`** — Ambiguity or open detail identified during consolidation that must be confirmed before or during formal SRS / Milestone 3 execution.

---

## 1. Project Overview

**CampusFix** is a Campus Facility Complaint and Maintenance Management System designed for **Universitas Muhammadiyah Yogyakarta (UMY)** `[Approved]`. The system provides a mobile-first reporting, coordination, and maintenance-tracking workflow connecting campus facility users (**Reporters**), facility administrators (**Admins**), and maintenance personnel (**Technicians**).

Version 1.0 consists of:
- An **Android client application** built with Jetpack Compose, MVVM architecture, Navigation Compose, Retrofit/OkHttp, local SQLite storage for offline complaint drafts and cached categories, and Android Keystore-backed encrypted token storage `[Approved]` `[Implementation Decision]`.
- A **modular PHP REST API backend** (`API_CampusFix`) running on **Apache HTTP Server** and **MySQL** via **XAMPP**, using PDO prepared statements, JSON payloads, multipart image uploads, and private local filesystem image storage `[Approved]` `[Implementation Decision]`.

---

## 2. Background and Problem Statement

In a university environment such as UMY, campus facility issues (electrical faults, plumbing leaks, damaged classroom furniture, structural defects, sanitation needs, and shared IT/network failures) occur daily across multiple buildings and rooms `[Assumption]`. Without a centralized digital workflow:

1. Facility issues reported informally lack standardized categorization, clear location details, and photographic evidence.
2. Administrators lack a unified queue to track complaint status, assign technicians, record status transitions, and verify completed repairs.
3. Technicians lack a dedicated view of their active maintenance tasks and a structured way to submit photographic completion evidence.
4. Reporters have no transparent way to draft complaints offline when campus connectivity is unavailable or track repair progress from submission to resolution.

CampusFix addresses these gaps with a role-scoped, auditable workflow covering offline-capable complaint drafting, structured complaint intake, technician assignment tracking, evidence-based completion reporting with Admin review/rework, status audit history, and in-app notifications.

---

## 3. Objectives

1. Enable **Reporters** to register publicly, compose complaint drafts offline (once categories are cached), submit categorized facility complaints with manual location and optional photos, and track resolution progress `[Approved]`.
2. Enable **Admins** to manage Reporter and Technician accounts (without allowing UI/API Admin creation or promotion), manage all complaints (including full remote CRUDS), assign/reassign active Technicians, review completion evidence, request rework, and transition complaints to final states `[Approved]`.
3. Enable **Technicians** to view only their currently assigned active tasks and submit mandatory photographic and written completion evidence `[Approved]`.
4. Maintain an immutable status-change audit trail (`COMPLAINT_STATUS_HISTORY`) and historical completion reports (`COMPLETION_REPORTS`), while maintaining one current assignment record (`ASSIGNMENTS`) per complaint `[Approved]`.
5. Deliver a clean, maintainable local XAMPP + LAN Android demonstration system compliant with course/lecturer technical expectations `[Approved]`.

---

## 4. Scope and System Boundaries

### 4.1 In-Scope for v1.0
- Role-based authentication and session management (JWT 15-minute access tokens + 7-day hashed opaque refresh tokens with rotation, logout revocation, and deactivation bulk revocation) `[Approved]`.
- Public self-registration for `REPORTER` accounts only `[Approved]`.
- Admin user management for `REPORTER` and `TECHNICIAN` accounts (create, read, update, role switch between `REPORTER` and `TECHNICIAN`, disable/reactivate, soft delete) `[Approved]`.
- Six predefined, seeded complaint categories (`COMPLAINT_CATEGORIES`) retrieved via `GET /api/v1/categories` and cached locally on Android `[Approved]`.
- Offline SQLite `ComplaintDraft` management (full local CRUDS) with mandatory category selection `[Approved]`.
- Remote MySQL `Complaint` management (Reporter submission & own-complaint viewing/filtering; full Admin CRUDS including creating complaints without a Reporter) `[Approved]`.
- Technician assignment & reassignment maintaining one current assignment record per complaint (`ASSIGNMENTS.complaint_id` `UNIQUE`; reassignment updates that record in place while preserving status history and completion reports) `[Approved]`.
- Technician completion report submission (mandatory photo + remark, multiple reports allowed) and Admin review (Approve → `COMPLETED`, Close → `CLOSED` with remark, or Request Rework → stays `ASSIGNED_IN_PROGRESS`) `[Approved]`.
- In-app notifications fetched on screen entry or manual refresh `[Approved]`.
- Role-specific, database-backed dashboard summaries `[Approved]`.
- Local XAMPP demonstration over LAN `[Approved]`.

### 4.2 Out-of-Scope for v1.0
See **Section 19 (Explicitly Excluded Features)** for the complete exclusion list.

---

## 5. Stakeholders and User Roles

| Role (Canonical Value) | Description | Provisioning Method | Primary Responsibilities |
|---|---|---|---|
| **Reporter** (`REPORTER`) | Campus students, lecturers, or staff reporting facility issues `[Assumption]` | Public self-registration (`POST /api/v1/auth/register`) or Admin user management `[Approved]` | Manage local drafts (CRUDS), submit complaints, view/filter own complaints, view assigned technician & completion reports on own complaints, view dashboard, manage own notifications `[Approved]` |
| **Administrator** (`ADMIN`) | Campus facility management staff overseeing triage, user accounts, assignments, and closure `[Assumption]` | **Provisioned exclusively outside the application** via controlled database seeding or deployment (`no Admin registration screen`) `[Approved]` | Manage `REPORTER` & `TECHNICIAN` accounts, full CRUDS on remote complaints (including Admin-created without Reporter), assign/reassign active Technicians, review completion reports, request rework, update/close complaint statuses, view Admin dashboard, manage own notifications `[Approved]` |
| **Technician** (`TECHNICIAN`) | Maintenance staff performing physical inspections and repairs `[Assumption]` | Created/managed by Admin via user management `[Approved]` | View assigned active tasks & task details (including category), submit completion reports (mandatory photo & remark; resubmit after rework), view Technician dashboard, manage own notifications `[Approved]` |

**Strict Role Isolation Rules `[Approved]`:**
- There is **no** Admin registration screen.
- Admin cannot create another Admin account through the UI or API.
- Admin cannot promote a `REPORTER` or `TECHNICIAN` to `ADMIN`.
- Normal user-management API operations must reject any request attempting to create or assign the `ADMIN` role.

---

## 6. Functional Requirements

Each functional requirement specifies the **Role(s)** authorized to trigger or benefit from it and the **Expected System Behavior**.

### 6.1 Authentication & Session Management

| ID | Role(s) | Requirement & Expected System Behavior | Status |
|---|---|---|---|
| **FR-001** | Unauthenticated User (`REPORTER` candidate) | **Public Reporter Registration:** The system shall allow public registration (`POST /api/v1/auth/register`) with full name, unique email, and password. The system shall always assign role `REPORTER`, hash the password securely, reject duplicate emails, and reject any attempt to specify `ADMIN` or `TECHNICIAN`. | `[Approved]` |
| **FR-002** | `REPORTER`, `ADMIN`, `TECHNICIAN` | **User Login:** The system shall authenticate users via email and password (`POST /api/v1/auth/login`), verify the password hash, verify `is_active = true` and `deleted_at IS NULL`, reject inactive or soft-deleted accounts, and issue a 15-minute JWT access token and a 7-day opaque refresh token (storing only the token hash in `AUTH_TOKENS`). | `[Approved]` |
| **FR-003** | `REPORTER`, `ADMIN`, `TECHNICIAN` | **Multiple Active Sessions:** The system shall allow a single user to hold multiple active refresh-token sessions concurrently across devices/logins. | `[Approved]` |
| **FR-004** | `REPORTER`, `ADMIN`, `TECHNICIAN` | **Token Refresh & Rotation:** The system shall provide a token refresh endpoint (`POST /api/v1/auth/refresh`) that validates the submitted refresh token hash (unrevoked, unexpired, user active and not soft-deleted), revokes the used refresh token, and returns a newly issued JWT access token (15m) and rotated refresh token (7d). | `[Approved]` |
| **FR-005** | `REPORTER`, `ADMIN`, `TECHNICIAN` | **Logout:** The system shall provide a visible Logout option in the Account/Settings area for all roles and expose `POST /api/v1/auth/logout`, revoking the current session's refresh token in `AUTH_TOKENS` and clearing locally stored tokens on the Android client. An already-issued JWT access token may remain valid until its 15-minute expiration (no access-token blacklist is maintained), while protected API requests enforce active and non-deleted user status. | `[Approved]` |
| **FR-006** | `ADMIN` (on target `REPORTER`/`TECHNICIAN`) | **Session Revocation on Deactivation:** When an account is deactivated (`is_active = false`) or soft-deleted, the system shall revoke all active refresh tokens belonging to that user in `AUTH_TOKENS`. | `[Approved]` |
| **FR-007** | `REPORTER`, `ADMIN`, `TECHNICIAN` | **Role-Based Route Protection:** All protected API endpoints shall require a valid Bearer JWT access token and verify that the authenticated user's canonical role (`REPORTER`, `ADMIN`, or `TECHNICIAN`) and active status permit the requested operation. | `[Approved]` |

### 6.2 User Management (Admin)

| ID | Role(s) | Requirement & Expected System Behavior | Status |
|---|---|---|---|
| **FR-008** | `ADMIN` | **List, Search & Filter Users:** Admin shall be able to retrieve a list of user accounts (`REPORTER` and `TECHNICIAN` / non-deleted scopes as defined) with keyword search and role filtering, plus view individual user details. | `[Approved]` |
| **FR-009** | `ADMIN` | **Create Reporter/Technician Accounts:** Admin shall be able to create `TECHNICIAN` and `REPORTER` accounts with name, unique email, password, and role. Attempts to create an `ADMIN` account shall be rejected by the API. | `[Approved]` |
| **FR-010** | `ADMIN` | **Edit User & Switch Role (Reporter ↔ Technician):** Admin shall be able to edit user profile details and change a user's role strictly between `REPORTER` and `TECHNICIAN`. Attempts to promote any user to `ADMIN` or modify an `ADMIN` role via normal user management shall be rejected. | `[Approved]` |
| **FR-011** | `ADMIN` | **Disable / Reactivate User:** Admin shall be able to disable (`is_active = false`, revoking all active refresh tokens) and reactivate (`is_active = true`) `REPORTER` and `TECHNICIAN` accounts. | `[Approved]` |
| **FR-012** | `ADMIN` | **Soft Delete User:** Admin shall be able to soft-delete `REPORTER` and `TECHNICIAN` accounts (`DELETE /api/v1/users/{id}`) by setting `deleted_at` (and revoking all active sessions), preventing login while preserving referential audit integrity. A soft-deleted user's email remains permanently reserved under the `UNIQUE` constraint on `USERS.email` (no email reuse). | `[Approved]` |

### 6.3 Predefined Complaint Categories

| ID | Role(s) | Requirement & Expected System Behavior | Status |
|---|---|---|---|
| **FR-013** | `REPORTER`, `ADMIN`, `TECHNICIAN` | **Retrieve Predefined Categories:** The system shall provide an authenticated `GET /api/v1/categories` endpoint accessible to `REPORTER`, `ADMIN`, and `TECHNICIAN` returning the six seeded categories (`id`, `name`, `description`). | `[Approved]` |
| **FR-014** | System / Database | **No Category Management in v1.0 & Delete Protection:** The system shall provide no UI or API to create, edit, or delete categories in v1.0, and the database foreign key `COMPLAINTS.category_id` shall enforce `ON DELETE RESTRICT` so categories cannot be deleted while referenced. | `[Approved]` |

### 6.4 Local Complaint Drafts (Android Offline CRUDS)

| ID | Role(s) | Requirement & Expected System Behavior | Status |
|---|---|---|---|
| **FR-015** | `REPORTER` | **Offline Category Caching & Pre-Sync Guard:** The Android app shall cache categories fetched from `GET /api/v1/categories` in local SQLite (`CachedComplaintCategory`). If opened offline before any category sync has succeeded, existing drafts shall remain accessible, while creating or saving a new draft shall be blocked with a clear message stating an internet connection is required to load complaint categories. | `[Approved]` |
| **FR-016** | `REPORTER` | **Create, Read, Update, Delete & Search Local Drafts (CRUDS) with User Isolation:** Once categories are available (online or cached offline), the Reporter shall be able to create, view, edit, delete (cleaning up local app-private photo files), and search local drafts stored in Android SQLite (searching across title, description, location, and category). Every saved draft shall store the authenticated Reporter's `userId` and mandatory `category_id`; all local draft operations shall be scoped to the current authenticated Reporter so one Reporter cannot see another Reporter's drafts after account switching on the same device. | `[Approved]` |
| **FR-017** | `REPORTER` | **Submit Saved Draft:** When submitting a saved draft to `POST /api/v1/complaints`, the backend shall validate all fields and `category_id`. On confirmed API success, the Android client shall delete the local draft and its local photo; on network or API failure, both the draft (with selected `category_id`) and its local photo shall be preserved. | `[Approved]` |

### 6.5 Complaint Submission & Management (Remote MySQL)

| ID | Role(s) | Requirement & Expected System Behavior | Status |
|---|---|---|---|
| **FR-018** | `REPORTER` | **Submit Complaint:** Reporter shall submit a complaint with mandatory title, description, manually entered location, mandatory `category_id`, and optional photo (JPEG/PNG/WebP, max 5 MB). The backend shall validate `category_id` against `COMPLAINT_CATEGORIES`, store the photo privately if present, set status `UNDER_REVIEW`, record initial status history, and notify all active Admins. | `[Approved]` |
| **FR-019** | `REPORTER` | **View & Filter Own Complaints:** Reporter shall view only complaints where `reporter_id` matches the authenticated user, filterable by keyword, status, and category using combined `AND` logic, and view complaint details (status, category, photo via authenticated endpoint, assigned Technician, and completion reports). | `[Approved]` |
| **FR-020** | `ADMIN` | **Admin Complaint CRUDS (Including Optional Reporter):** Admin shall have full remote CRUDS on `COMPLAINTS`: **Create** complaints with mandatory `category_id` and without requiring a Reporter (`reporter_id = NULL`, `created_by_admin_id = Admin ID`; each complaint must have **exactly one** of `reporter_id` or `created_by_admin_id` populated—never both and never neither), **Read** all complaints, **Update** complaint details (including changing `category_id`; ordinary edits without status change do not insert `COMPLAINT_STATUS_HISTORY`), **Delete** (hard-delete after confirmation, cascading dependent DB records and deleting linked server image files), and **Search/Filter** all complaints by keyword, status, and category using combined `AND` logic. | `[Approved]` |

### 6.6 Technician Assignment & Reassignment

| ID | Role(s) | Requirement & Expected System Behavior | Status |
|---|---|---|---|
| **FR-021** | `ADMIN` | **Assign & Reassign Technician:** Admin shall be able to assign or reassign (`POST /api/v1/complaints/{id}/assign`) an active (`is_active = true`, `deleted_at IS NULL`) `TECHNICIAN` to a non-terminal complaint (`UNDER_REVIEW` or `ASSIGNED_IN_PROGRESS`). Each complaint has at most one current `ASSIGNMENTS` record (`complaint_id` `UNIQUE`), enforced inside a database transaction with appropriate locking and validation. Initial assignment creates the `ASSIGNMENTS` record; reassignment updates the existing record's `technician_id`, `assigned_by_admin_id`, and `assigned_at` rather than creating a separate historical assignment record. The operation transitions `UNDER_REVIEW` → `ASSIGNED_IN_PROGRESS` (recording `COMPLAINT_STATUS_HISTORY`) when applicable, preserves completion reports and status history, notifies the newly assigned Technician, and notifies the previously assigned Technician that they have been unassigned (without duplicate notifications). | `[Approved]` |
| **FR-022** | `TECHNICIAN` | **View Currently Assigned Tasks:** Technician shall view and search only complaints whose current `ASSIGNMENTS` record identifies that Technician, and view task details including title, description, location, category name, original Reporter photo (via authenticated endpoint), assignment timestamp, and current status. Technician UI shall not include category filtering. | `[Approved]` |

### 6.7 Completion Reports, Rework & Status Lifecycle

| ID | Role(s) | Requirement & Expected System Behavior | Status |
|---|---|---|---|
| **FR-023** | `TECHNICIAN` | **Submit Completion Report:** A Technician holding the current assignment record on a complaint in `ASSIGNED_IN_PROGRESS` shall submit a completion report (`POST /api/v1/complaints/{id}/completion-report`) with a mandatory photo (JPEG/PNG/WebP, max 5 MB) and mandatory remark. New reports start with `review_status = PENDING`. If DB insert fails, the uploaded photo shall be deleted. Submission shall preserve prior completion reports, notify all active Admins, and leave complaint status unchanged (`ASSIGNED_IN_PROGRESS`). | `[Approved]` |
| **FR-024** | `ADMIN`, `REPORTER`, `TECHNICIAN` | **View Completion Reports & Authenticated Images:** Admin (all complaints), Reporter (own complaints), and Technician (assigned tasks) shall retrieve completion reports and view complaint/completion photos via authenticated API endpoints that verify ownership/role authorization before streaming the image file. | `[Approved]` |
| **FR-025** | `ADMIN` | **Review Report — Mark Completed:** After reviewing a complaint with at least one completion report in `ASSIGNED_IN_PROGRESS`, Admin may approve the report (setting `review_status = APPROVED`, `reviewed_by_admin_id`, and `reviewed_at`) and mark the complaint `COMPLETED` (terminal state), record `COMPLAINT_STATUS_HISTORY`, and notify the associated Reporter (if `reporter_id` is not `NULL`). | `[Approved]` |
| **FR-026** | `ADMIN` | **Review Report — Request Rework:** Admin may reject/request rework on a submitted completion report by setting `review_status = REWORK_REQUESTED` with a mandatory non-empty `review_remark`, `reviewed_by_admin_id`, and `reviewed_at`. The complaint status shall remain `ASSIGNED_IN_PROGRESS`, the currently assigned Technician shall be notified, and the Technician may submit another completion report while preserving all historical completion reports. | `[Approved]` |
| **FR-027** | `ADMIN` | **Close Complaint with Mandatory Remark:** Admin may transition a complaint from `UNDER_REVIEW` or `ASSIGNED_IN_PROGRESS` to `CLOSED` (terminal state), requiring a non-empty `admin_closure_remark`, saving the remark on the complaint and in `COMPLAINT_STATUS_HISTORY`, and notifying the associated Reporter (if `reporter_id` is not `NULL`). | `[Approved]` |
| **FR-028** | `ADMIN` (Read), System (Write) | **Immutable Status History & Terminal State Protection:** The system shall reject any status transition out of `COMPLETED` or `CLOSED`, record initial status (`UNDER_REVIEW`) and every status transition in `COMPLAINT_STATUS_HISTORY`, omit history rows on ordinary edits without status changes, and prohibit editing or deleting history records via the application. | `[Approved]` |

### 6.8 Notifications & Dashboards

| ID | Role(s) | Requirement & Expected System Behavior | Status |
|---|---|---|---|
| **FR-029** | System Triggers → Targeted Recipients | **Event-Driven Notification Generation:** The backend shall create individual `NOTIFICATIONS` rows without duplicates for: (a) all active `ADMIN` users when a complaint is submitted; (b) the newly assigned `TECHNICIAN` on assignment/reassignment, plus the previously assigned `TECHNICIAN` (unassigned) on reassignment; (c) all active `ADMIN` users when a completion report is submitted; (d) the currently assigned `TECHNICIAN` when Admin requests rework; (e) the associated `REPORTER` on complaint status changes (no notification created if `reporter_id IS NULL`). | `[Approved]` |
| **FR-030** | `REPORTER`, `ADMIN`, `TECHNICIAN` | **Retrieve & Mark Own Notifications Read:** Authenticated users shall retrieve their own notifications on screen entry or manual refresh (`GET /api/v1/notifications`) and mark their own notifications as read (`PATCH /api/v1/notifications/{id}/read`, setting `is_read = true` and `read_at`), returning `404` if missing or owned by another user. No push notifications or background polling shall be used. | `[Approved]` |
| **FR-031** | `REPORTER`, `ADMIN`, `TECHNICIAN` | **Role-Specific Database-Backed Dashboards:** Each role shall receive a database-backed summary dashboard (Reporter: own complaint counts for Total, Under Review, In Progress, Completed, and Closed + recent complaints; Admin: system-wide complaint counts by status + total users + recent complaints; Technician: assigned task counts + in-progress/report counts + recent tasks). | `[Approved]` |

---

## 7. Complaint Lifecycle

### 7.1 Canonical Statuses `[Approved]`
| Canonical Value | Meaning | Terminal? |
|---|---|---|
| `UNDER_REVIEW` | Newly created complaint awaiting Admin triage | No |
| `ASSIGNED_IN_PROGRESS` | Active Technician assigned; maintenance/rework in progress | No |
| `COMPLETED` | Admin verified maintenance completion report | **Yes** |
| `CLOSED` | Admin closed complaint with mandatory closure remark | **Yes** |

### 7.2 Allowed Transitions `[Approved]`
- Initial creation (Reporter or Admin-created): `NULL` → `UNDER_REVIEW` (recorded in `COMPLAINT_STATUS_HISTORY`).
- `UNDER_REVIEW` → `ASSIGNED_IN_PROGRESS` (when Admin assigns an active Technician; recorded in `COMPLAINT_STATUS_HISTORY`).
- `UNDER_REVIEW` → `CLOSED` (requires mandatory Admin closure remark; recorded in `COMPLAINT_STATUS_HISTORY`).
- `ASSIGNED_IN_PROGRESS` → `COMPLETED` (after Admin reviews completion report; recorded in `COMPLAINT_STATUS_HISTORY`).
- `ASSIGNED_IN_PROGRESS` → `CLOSED` (requires mandatory Admin closure remark; recorded in `COMPLAINT_STATUS_HISTORY`).
- **Rework loop:** Admin requests rework on `ASSIGNED_IN_PROGRESS` with a mandatory remark → status **remains** `ASSIGNED_IN_PROGRESS` (not a status transition).
- **Forbidden:** Reopening `COMPLETED` or `CLOSED`, skipping states (e.g., `UNDER_REVIEW` → `COMPLETED`), or auto-changing status upon Technician completion report submission.

---

## 8. Complaint Categories

CampusFix v1.0 enforces **six predefined, seeded categories** stored in `COMPLAINT_CATEGORIES` `[Approved]`:

| Seed Order | `name` (`VARCHAR(100)`, `UNIQUE`, `NOT NULL`) | `description` (`VARCHAR(255)`, `NOT NULL`) |
|---:|---|---|
| 1 | `Electrical Problems` | Lights, switches, power outlets and electrical installations. |
| 2 | `Plumbing & Water` | Leaking pipes, faucets, toilets, drainage and water supply. |
| 3 | `Furniture & Fixtures` | Desks, chairs, doors, windows, cabinets and other fixtures. |
| 4 | `Building & Structural` | Walls, ceilings, floors, roofs and structural damage. |
| 5 | `Cleaning & Sanitation` | Dirty facilities, waste disposal and restroom cleanliness. |
| 6 | `IT & Network` | Campus Wi-Fi, network connections, projectors and shared IT equipment. |

**Category Rules `[Approved]`:**
- Mandatory (`NOT NULL`) for every complaint (Reporter-created and Admin-created) and every local draft.
- Retrieved dynamically from `GET /api/v1/categories` (authenticated; accessible to `REPORTER`, `ADMIN`, and `TECHNICIAN`), never independently hardcoded across screens.
- Backend validates submitted `category_id` exists in `COMPLAINT_CATEGORIES`.
- `COMPLAINTS.category_id` uses `ON DELETE RESTRICT`; categories cannot be deleted while referenced and have no CRUD management UI/API in v1.0.
- Used for combined `AND` filtering (keyword + status + category) by Reporter and Admin; displayed only (no filter) in Technician task details.

---

## 9. Database Requirements and Data Dictionary

### 9.1 Server-Side MySQL Schema (`utf8mb4`)

> **Note on Physical Details:** All table schemas, column lengths, keys, nullability, and `ON DELETE` rules below are `[Approved]` for CampusFix v1.0.

#### Table 1: `USERS`
| Column | SQL Type | Key / Constraints | Nullable | Description |
|---|---|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | `PK` | No | Unique user identifier |
| `name` | `VARCHAR(150)` | `NOT NULL` | No | Full name |
| `email` | `VARCHAR(191)` | `UNIQUE`, `NOT NULL` | No | Login email address (permanently reserved even after soft deletion) |
| `password_hash` | `VARCHAR(255)` | `NOT NULL` | No | Securely hashed password (`password_hash()`) |
| `role` | `ENUM` / `VARCHAR(20)` | `NOT NULL`, Index | No | Canonical: `REPORTER`, `ADMIN`, `TECHNICIAN` |
| `is_active` | `TINYINT(1)` / `BOOLEAN` | `NOT NULL`, `DEFAULT 1`, Index | No | Account active flag; `0` blocks login & revokes tokens |
| `deleted_at` | `DATETIME` | `NULL`, Index | Yes | Soft-delete timestamp |
| `created_at` | `DATETIME` / `TIMESTAMP` | `NOT NULL` | No | Creation timestamp |
| `updated_at` | `DATETIME` / `TIMESTAMP` | `NOT NULL` | No | Last update timestamp |

#### Table 2: `AUTH_TOKENS`
| Column | Logical / SQL Type | Key / Constraints | Nullable | Description |
|---|---|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | `PK` | No | Token record identifier |
| `user_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE CASCADE`, Index | No | Owning user |
| `token_hash` | `CHAR(64)` / `VARCHAR(255)` | `UNIQUE`, `NOT NULL` | No | Secure cryptographic hash of opaque 7-day refresh token |
| `expires_at` | `DATETIME` | `NOT NULL`, Index | No | Expiration timestamp (7 days from issuance) |
| `revoked_at` | `DATETIME` | `NULL`, Index | Yes | Set on rotation, logout, or account deactivation |
| `created_at` | `DATETIME` | `NOT NULL` | No | Issuance timestamp |

#### Table 3: `COMPLAINT_CATEGORIES` `[Approved Physical Schema]`
| Column | SQL Type | Key / Constraints | Nullable | Description |
|---|---|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | `PK` | No | Category identifier |
| `name` | `VARCHAR(100)` | `UNIQUE`, `NOT NULL` | No | Predefined category name |
| `description` | `VARCHAR(255)` | `NOT NULL` | No | Category description |
| `created_at` | `TIMESTAMP` | `NOT NULL` | No | Creation timestamp (no `updated_at` column) |

#### Table 4: `COMPLAINTS`
| Column | Logical / SQL Type | Key / Constraints | Nullable | Description |
|---|---|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | `PK` | No | Complaint identifier |
| `reporter_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE SET NULL`, Index | Yes | Submitting Reporter (`NULL` if Admin-created or deleted Reporter; mutually exclusive with `created_by_admin_id`) |
| `created_by_admin_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE RESTRICT`, Index | Yes | Admin creator (`NULL` if Reporter-created; mutually exclusive with `reporter_id`) |
| `category_id` | `INT UNSIGNED` | `FK → COMPLAINT_CATEGORIES.id`, `ON DELETE RESTRICT`, Index | No | Mandatory category reference |
| `title` | `VARCHAR(200)` | `NOT NULL`, Index | No | Complaint summary title |
| `description` | `TEXT` | `NOT NULL` | No | Detailed facility issue description |
| `location` | `VARCHAR(200)` | `NOT NULL`, Index | No | Manually entered campus location |
| `photo_path` | `VARCHAR(255)` | `NULL` | Yes | Private server relative path to optional complaint photo |
| `status` | `VARCHAR(30)` / `ENUM` | `NOT NULL`, Index | No | Canonical: `UNDER_REVIEW`, `ASSIGNED_IN_PROGRESS`, `COMPLETED`, `CLOSED` |
| `admin_closure_remark` | `TEXT` | `NULL` | Yes | Mandatory Admin remark when `status = CLOSED` |
| `created_at` | `DATETIME` | `NOT NULL`, Index | No | Creation timestamp |
| `updated_at` | `DATETIME` | `NOT NULL` | No | Last update timestamp |

#### Table 5: `ASSIGNMENTS`
| Column | Logical / SQL Type | Key / Constraints | Nullable | Description |
|---|---|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | `PK` | No | Assignment identifier |
| `complaint_id` | `INT UNSIGNED` | `FK → COMPLAINTS.id`, `UNIQUE`, `ON DELETE CASCADE`, Index | No | Target complaint (at most one assignment record per complaint) |
| `technician_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE RESTRICT`, Index | No | Currently assigned active Technician |
| `assigned_by_admin_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE RESTRICT`, Index | No | Assigning Admin |
| `assigned_at` | `DATETIME` | `NOT NULL` | No | Assignment timestamp |

#### Table 6: `COMPLETION_REPORTS`
| Column | SQL Type | Key / Constraints | Nullable | Description |
|---|---|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | `PK` | No | Completion report identifier |
| `complaint_id` | `INT UNSIGNED` | `FK → COMPLAINTS.id`, `ON DELETE CASCADE`, Index | No | Target complaint (multiple reports allowed) |
| `technician_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE RESTRICT`, Index | No | Submitting Technician |
| `photo_path` | `VARCHAR(255)` | `NOT NULL` | No | Private server relative path to mandatory completion photo |
| `remark` | `TEXT` | `NOT NULL` | No | Mandatory maintenance remark |
| `submitted_at` | `DATETIME` | `NOT NULL` | No | Submission timestamp |
| `review_status` | `VARCHAR(20)` | `NOT NULL`, `DEFAULT 'PENDING'`, Index | No | Canonical: `PENDING`, `APPROVED`, `REWORK_REQUESTED` |
| `review_remark` | `TEXT` | `NULL` | Yes | Mandatory when `review_status = REWORK_REQUESTED` |
| `reviewed_by_admin_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE RESTRICT`, Index | Yes | Reviewing Admin |
| `reviewed_at` | `DATETIME` | `NULL` | Yes | Admin review timestamp |

#### Table 7: `NOTIFICATIONS`
| Column | SQL Type | Key / Constraints | Nullable | Description |
|---|---|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | `PK` | No | Notification identifier |
| `user_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE CASCADE`, Index | No | Recipient user |
| `complaint_id` | `INT UNSIGNED` | `FK → COMPLAINTS.id`, `ON DELETE CASCADE`, Index | Yes | Related complaint |
| `title` | `VARCHAR(150)` | `NOT NULL` | No | Notification heading |
| `message` | `TEXT` | `NOT NULL` | No | Notification body text |
| `is_read` | `TINYINT(1)` / `BOOLEAN` | `NOT NULL`, `DEFAULT 0`, Index | No | Read state |
| `read_at` | `DATETIME` | `NULL` | Yes | Timestamp when marked read |
| `created_at` | `DATETIME` | `NOT NULL`, Index | No | Creation timestamp |

#### Table 8: `COMPLAINT_STATUS_HISTORY`
| Column | Logical / SQL Type | Key / Constraints | Nullable | Description |
|---|---|---|---|---|
| `id` | `INT UNSIGNED AUTO_INCREMENT` | `PK` | No | History entry identifier |
| `complaint_id` | `INT UNSIGNED` | `FK → COMPLAINTS.id`, `ON DELETE CASCADE`, Index | No | Target complaint |
| `changed_by_user_id` | `INT UNSIGNED` | `FK → USERS.id`, `ON DELETE RESTRICT`, Index | No | Actor who initiated creation or transition |
| `old_status` | `VARCHAR(30)` / `ENUM` | `NULL` | Yes | Prior status (`NULL` on initial complaint creation) |
| `new_status` | `VARCHAR(30)` / `ENUM` | `NOT NULL` | No | New canonical status |
| `remark` | `TEXT` | `NULL` | Yes | Optional transition remark (populated on `CLOSED`) |
| `created_at` | `DATETIME` | `NOT NULL`, Index | No | History entry creation timestamp |

### 9.2 Foreign Key Deletion, Integrity & Indexing Summary `[Approved]`
- **Approved `ON DELETE` Matrix:** `Category → Complaint: RESTRICT`, `Reporter → Complaint: SET NULL`, `Admin creator → Complaint: RESTRICT`, `User → Assignment: RESTRICT`, `User → Completion Report (technician_id, reviewed_by_admin_id): RESTRICT`, `User → Status History: RESTRICT`, `Complaint → Assignment: CASCADE`, `Complaint → Completion Report: CASCADE`, `Complaint → Status History: CASCADE`, `Complaint → Notification: CASCADE`, `User → Notification: CASCADE`, `User → Auth Token: CASCADE`.
- **Complaint Creator Mutual Exclusivity:** Each complaint must be associated with exactly one creator (`reporter_id` OR `created_by_admin_id`)—never both NULL and never both populated simultaneously (enforced via DB `CHECK` constraint or equivalent server-side validation).
- **Single Current Assignment Integrity:** Each complaint has at most one assignment record (`ASSIGNMENTS.complaint_id` `UNIQUE`). Reassignment updates the existing record rather than creating another record, executed inside a database transaction with appropriate locking and validation to prevent concurrent conflicts.
- **Required Indexes:** All FK columns, `COMPLAINTS.status`, `COMPLAINTS.category_id`, `COMPLAINTS.reporter_id`, `COMPLETION_REPORTS.review_status`, `USERS.role`, `USERS.is_active`, `NOTIFICATIONS.user_id` + `is_read`, and frequently searched fields (`COMPLAINTS.title`, `COMPLAINTS.location`, `USERS.name`, `USERS.email`) `[Approved]`.

### 9.3 Client-Side Android SQLite Schema `[Approved]`
- **`CachedComplaintCategory`:** `id` (PK), `name`, `description` (synced from `GET /api/v1/categories`).
- **`ComplaintDraft`:** `id` (PK), `userId` (authenticated Reporter owner ID for multi-user device isolation), `categoryId` (mandatory), `categoryName` (nullable cached display string), `title`, `description`, `location`, `photoUri` (nullable app-private URI), `createdAt`, `updatedAt`. Stored strictly in local Android SQLite (no Room, no cloud sync).

---

## 10. Authentication and Authorization

- **Token Architecture `[Approved]`:**
  - **Access Token:** Signed **JWT** with **15-minute** lifetime, sent on protected requests via `Authorization: Bearer <jwt>`.
  - **Refresh Token:** Cryptographically random **opaque token** with **7-day** lifetime; **only its secure hash** is persisted in MySQL `AUTH_TOKENS`.
  - **Rotation & Revocation:** Successful `POST /api/v1/auth/refresh` revokes the presented refresh token and issues a new JWT + new refresh token. `POST /api/v1/auth/logout` revokes the current refresh token, and the Android client clears its locally stored tokens. An already-issued JWT access token may remain valid until its 15-minute expiration (no access-token blacklist or extra revocation service is maintained). Deactivating or soft-deleting a user revokes **all** active refresh tokens for that user.
  - **Multi-Session & Client Storage:** Multiple concurrent active sessions per user are allowed. Android stores tokens in **Android Keystore-backed encrypted storage**.
- **Authorization Rules `[Approved]`:** Every protected API request validates JWT signature/expiration, verifies the user's active (`is_active = 1`) and non-deleted (`deleted_at IS NULL`) status (preventing deactivated or soft-deleted accounts from continuing to access protected resources), and enforces canonical role (`REPORTER`, `ADMIN`, `TECHNICIAN`) and resource ownership/assignment scope.

---

## 11. Notification Requirements

1. **Triggers & Recipients `[Approved]`:**
   - New complaint submitted → one notification per **active Admin** (`role = 'ADMIN' AND is_active = 1 AND deleted_at IS NULL`).
   - Complaint assigned or reassigned → notification to the **newly assigned Technician**; on reassignment, also notify the **previously assigned Technician** that they have been unassigned (without creating duplicate notifications).
   - Completion report submitted → one notification per **active Admin**.
   - Admin requests rework on a completion report → notification to the **currently assigned Technician**.
   - Complaint status changed (`ASSIGNED_IN_PROGRESS`, `COMPLETED`, `CLOSED`) → notification to the **associated Reporter**, skipped if `reporter_id IS NULL`.
2. **Storage & Access `[Approved]`:** Each recipient owns a separate `NOTIFICATIONS` record (`user_id`, optional `complaint_id`, `title`, `message`, `is_read`, nullable `read_at`, `created_at`). Users can read and mark read **only** their own notifications (`PATCH /api/v1/notifications/{id}/read` returns `404` otherwise).
3. **Delivery Mechanism `[Approved]`:** Fetched via `GET /api/v1/notifications` on notification screen entry or explicit manual refresh. **No push notifications (FCM) and no background polling** in v1.0.

---

## 12. Completion Reports and Rework

1. **Submission `[Approved]`:** Only the Technician identified by the complaint's current `ASSIGNMENTS` record on a complaint in `ASSIGNED_IN_PROGRESS` may submit a completion report (`POST /api/v1/complaints/{id}/completion-report`) containing a mandatory photo (JPEG/PNG/WebP, ≤ 5 MB) and mandatory remark. Each new report starts with `review_status = PENDING`.
2. **Multiple Reports & History `[Approved]`:** Multiple completion reports per complaint are allowed; all previously submitted reports are preserved in `COMPLETION_REPORTS`. Submitting a report never automatically alters complaint status.
3. **Admin Review Outcomes `[Approved]`:**
   - **Approve (`COMPLETED`):** Sets report `review_status = APPROVED`, records `reviewed_by_admin_id` and `reviewed_at`, sets complaint status to `COMPLETED` (terminal), logs `COMPLAINT_STATUS_HISTORY`, and notifies Reporter (if `reporter_id` not `NULL`).
   - **Request Rework:** Sets report `review_status = REWORK_REQUESTED`, requires a non-empty `review_remark`, records `reviewed_by_admin_id` and `reviewed_at`, keeps complaint status as `ASSIGNED_IN_PROGRESS` (no status history row), notifies the currently assigned Technician, and allows the Technician to submit another completion report.
   - **Close (`CLOSED`):** Requires a mandatory `admin_closure_remark`, sets complaint status to `CLOSED` (terminal), logs `COMPLAINT_STATUS_HISTORY`, and notifies Reporter (if `reporter_id` not `NULL`).

---

## 13. Offline Functionality

1. **Local Storage `[Approved]`:** Unsubmitted complaint drafts (`ComplaintDraft`) and cached categories (`CachedComplaintCategory`) are stored locally in Android SQLite; draft photos are copied into Android app-private file storage.
2. **Pre-Sync Offline Rule `[Approved]`:**
   - Category is mandatory for every complaint draft.
   - If the user opens the app offline **before** any category list has been cached: existing saved drafts remain accessible (view, search, delete), while creating or saving a new draft is **blocked** with a clear message explaining that an internet connection is required to load complaint categories.
3. **Post-Sync Offline Capability & User Isolation `[Approved]`:** Once `GET /api/v1/categories` has succeeded and cached the 6 categories locally, the Reporter can create, save, edit, search, and delete drafts offline in local SQLite (no Room, no cloud sync), always retaining the selected `category_id` and owner `userId`. All local draft listing, viewing, editing, deleting, and searching queries are scoped to the currently authenticated Reporter so switching accounts on the same device never exposes another Reporter's drafts.
4. **Sync/Submission Outcome `[Approved]`:** Submitting a draft calls `POST /api/v1/complaints` with `category_id` validated by the backend. Confirmed success deletes the local draft and local photo; any network or API failure preserves both intact.

---

## 14. REST API Requirements

- **Base URL & Versioning `[Implementation Decision]`:** `http://<host>/api/v1` (local VirtualHost `http://campusfix-api.local/api/v1` or LAN IP equivalent).
- **Format & Envelope `[Implementation Decision]`:** JSON request/response (`multipart/form-data` for complaint/completion photo uploads) using standardized `{ "success": bool, "message": string, "data": ..., "errors": ..., "meta": { "timestamp": ... } }` envelope.
- **Core Endpoint Groups `[Approved]`:**
  - `GET /api/v1/health` — Service health check *(implemented in Milestone 2)*.
  - **Authentication:** `POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `POST /api/v1/auth/refresh`, `POST /api/v1/auth/logout`.
  - **Categories:** `GET /api/v1/categories` — Authenticated category list (`REPORTER`, `ADMIN`, `TECHNICIAN`).
  - **User Management (`ADMIN` only; role-authorized on shared `/api/v1/users` routes, no Admin creation/promotion):**
    - `GET /api/v1/users`
    - `POST /api/v1/users`
    - `GET /api/v1/users/{id}`
    - `PATCH /api/v1/users/{id}` *(supports profile updates, role switch between `REPORTER` and `TECHNICIAN`, and `is_active` disable/reactivate)*
    - `DELETE /api/v1/users/{id}` *(soft delete)*
  - **Complaint Management (role-scoped authorization; combined `AND` filtering via query params for keyword, status, category):**
    - `GET /api/v1/complaints`
    - `POST /api/v1/complaints`
    - `GET /api/v1/complaints/{id}`
    - `PATCH /api/v1/complaints/{id}`
    - `DELETE /api/v1/complaints/{id}` *(Admin hard delete)*
  - **Assignment & Technician Tasks:**
    - `POST /api/v1/complaints/{id}/assign` (`ADMIN`)
    - `GET /api/v1/technician/tasks` (`TECHNICIAN` active assigned tasks)
  - **Completion Reports, Rework, Status & History:**
    - `POST /api/v1/complaints/{id}/completion-report` (`TECHNICIAN`), `GET /api/v1/complaints/{id}/completion-reports`
    - `PATCH /api/v1/complaints/{id}/status` (`ADMIN`), `POST /api/v1/complaints/{id}/rework` (`ADMIN`), `GET /api/v1/complaints/{id}/history`
  - **Authenticated Private Image Serving:** `GET /api/v1/complaints/{id}/photo`, `GET /api/v1/completion-reports/{id}/photo`.
  - **Notifications & Dashboards:** `GET /api/v1/notifications`, `PATCH /api/v1/notifications/{id}/read`, `GET /api/v1/dashboard`.

---

## 15. File Storage and Security

1. **Private Local Storage `[Approved]`:** Uploaded complaint photos (`storage/uploads/complaints/`) and completion report photos (`storage/uploads/completions/`) are stored in a private server-side local filesystem directory outside the public Apache document root (`public/`), with only relative paths/metadata stored in MySQL (never BLOB binaries).
2. **Upload Validation `[Approved]`:**
   - Formats: **JPEG, PNG, WebP** (`image/jpeg`, `image/png`, `image/webp`).
   - Max size: **5 MB** (`5242880` bytes).
   - Server validates file size, extension/MIME type, and **actual image content** (e.g., `finfo` / `getimagesize`) and generates safe randomized filenames to prevent path traversal or code execution.
   - Complaint photo is optional; completion photo is mandatory.
3. **Authenticated Serving & Cleanup `[Approved]`:** Images are streamed exclusively through authenticated API endpoints after verifying caller role and access permission (e.g., Reporter owns complaint, Technician is currently assigned, or Admin). Permanent Admin complaint deletion deletes associated complaint and completion image files from disk along with DB records inside/coordinated with the transaction; failed completion report DB inserts delete the newly uploaded file.

---

## 16. Nonfunctional Requirements

| ID | Category | Requirement | Status |
|---|---|---|---|
| **NFR-001** | Performance | Normal API requests should respond within **2 seconds** under expected academic-project load. *(Note: This is a **proposed test target**, not a measured result.)* | `[Proposed Test Target]` |
| **NFR-002** | Security | User passwords shall be stored using strong one-way password hashing (PHP `password_hash` / bcrypt or Argon2) and never stored or logged in plaintext. | `[Approved]` |
| **NFR-003** | Security | Protected API endpoints shall enforce Bearer JWT validation, active/non-deleted user status, canonical role authorization, and resource ownership/assignment checks. | `[Approved]` |
| **NFR-004** | Security | Database queries shall use PDO prepared statements with parameter binding to prevent SQL injection, and uploaded images shall pass MIME, size (≤ 5 MB), and actual image content validation before private storage. | `[Approved]` |
| **NFR-005** | Data Integrity | MySQL foreign keys (`RESTRICT`, `SET NULL`, `CASCADE`), transactions, and server-side validation shall preserve referential integrity across complaints, assignments, reports, status history, notifications, and tokens. | `[Approved]` |
| **NFR-006** | Reliability | Failed complaint or draft submissions (network error or API rejection) shall preserve local SQLite drafts and local draft photos without data loss. | `[Approved]` |
| **NFR-007** | Compatibility | The Android client shall be compatible with **Jetpack Compose**, follow **MVVM** architecture, and use **Navigation Compose**. | `[Approved]` |
| **NFR-008** | Usability & Localization | The v1.0 user interface and API validation/error messages shall be in **English**, and all forms shall perform client/server validation with clear, understandable error messages. | `[Approved]` |
| **NFR-009** | Availability | No formal production uptime SLA applies to v1.0 (local academic demonstration scope). | `[Approved]` |
| **NFR-010** | Maintainability & Backup | Local MySQL database backup and recovery shall be documented and executable via `mysqldump` / phpMyAdmin export and import alongside periodic copies of `storage/uploads/` so demo data can be restored cleanly. | `[Approved]` |

---

## 17. Architecture and Deployment

### 17.1 Local Demonstration Architecture `[Approved]`
- **Server Host:** Developer/demonstration Windows machine running **XAMPP**:
  - **Apache HTTP Server** (`public/` document root with `.htaccess` URL rewriting and `Authorization` header passthrough).
  - **PHP REST API** (modular layered architecture: Routing, Controllers, Services, Models, Middleware, Validators, Config, Utils; PHP 8.5.13 verified in XAMPP).
  - **MySQL Database** (`PDO`, `utf8mb4_unicode_ci`).
  - **Private Local Filesystem Storage** (`storage/uploads/complaints/`, `storage/uploads/completions/`).
- **Mobile Client:** **Android Jetpack Compose** application (MVVM + Navigation Compose + Repository Pattern + Retrofit/OkHttp + SQLite local drafts & cached categories + App-Private Storage + Android Keystore encrypted token storage).
- **Explicit Deployment Boundary:** There is **no** cloud server, cloud database, cloud file storage, VPS deployment, or public production deployment in v1.0.

### 17.2 LAN Connectivity Requirements for Android Devices `[Approved]`
1. The XAMPP host machine and physical Android test device(s) must be connected to the **same local area network (LAN)** / Wi-Fi subnet (or Android Emulator using `10.0.2.2`).
2. Apache must listen on the host's LAN interface (`Listen 80` / VirtualHost accessible via host LAN IP or local hostname).
3. Windows Firewall on the XAMPP host must allow inbound TCP traffic on the configured Apache HTTP port (e.g., port `80`) on the private/local network profile.
4. The Android client's Retrofit base URL must be configured to target the XAMPP host's LAN address (e.g., `http://<XAMPP-LAN-IP>/api/v1/` or mapped local host) with Android cleartext HTTP traffic permitted for the local demonstration host/network security config if using `http://` on LAN.

---

## 18. Lecturer Technical Compliance

### 18.1 Mandatory Course Technical Requirements `[Approved — Must Not Change]`
1. Android application built with **Jetpack Compose**.
2. **MVVM** presentation architecture.
3. **Navigator / Navigation Compose** for screen navigation.
4. **JWT Access Token** and **Refresh Token** authentication.
5. **Role-based authorization** (`REPORTER`, `ADMIN`, `TECHNICIAN`).
6. At least four interconnected primary server-side data entities (CampusFix defines 8 interconnected MySQL tables).
7. **Full CRUDS on local SQLite `ComplaintDraft`** (scoped by `userId`).
8. **Full CRUDS on remote MySQL `COMPLAINTS`** through Admin functionality.
9. **REST API with JSON** request/response format (`multipart/form-data` for image uploads).
10. **MySQL database** (local XAMPP via PDO).
11. **Local file saving and reading** (Android app-private storage for draft photos + server private filesystem storage for complaint/completion photos).
12. **No Room database** (raw/direct Android SQLite implementation only) and **local XAMPP + Apache + PHP + MySQL demonstration only** (no cloud deployment).

### 18.2 Teacher-Confirmed CRUDS Interpretation `[Approved]`
CampusFix satisfies the required **CRUDS** (**C**reate, **R**ead, **U**pdate, **D**elete, **S**earch) capability across exactly one local SQLite entity and one server-side MySQL entity:

1. **Local SQLite `ComplaintDraft` (Reporter on Android):** Supports full **CRUDS** (scoped to current authenticated Reporter's `userId`):
   - **C**reate local draft (with mandatory `category_id` and optional photo)
   - **R**ead / list & view saved local drafts
   - **U**pdate existing local draft details/category/photo
   - **D**elete local draft (and associated local photo)
   - **S**earch saved local drafts by keyword (title, description, location, category)
2. **Remote MySQL `COMPLAINTS` (Admin via PHP REST API):** Supports full **CRUDS**:
   - **C**reate complaint (with mandatory `category_id`; `reporter_id` optional)
   - **R**ead / list & inspect all complaints and details
   - **U**pdate complaint fields (including changing `category_id`)
   - **D**elete complaint permanently after confirmation (cascading dependent records and deleting server image files)
   - **S**earch & filter complaints (combined `AND` filtering across keyword, status, and category)

---

## 19. Explicitly Excluded Features

The following features are **explicitly excluded** from CampusFix v1.0 `[Approved]`:
- Admin public registration screen or UI/API creation/promotion of `ADMIN` accounts.
- Category management UI or API (creating, editing, or deleting `COMPLAINT_CATEGORIES`).
- Push notifications (e.g., Firebase Cloud Messaging) or background polling.
- Reopening `COMPLETED` or `CLOSED` complaints.
- Category-based automatic Technician assignment rules or Technician category filtering.
- Cloud servers, cloud databases, cloud object/file storage, VPS hosting, or public production deployment.
- Automated formal uptime SLA.
- Laravel, Node.js, microservices, or unnecessary backend frameworks.

---

## 20. Resolved Issues (OI-01–OI-08) and Assumptions

### 20.1 Resolution Register (OI-01 through OI-08)

All eight previously open issues (`OI-01` through `OI-08`) have been formally resolved and approved for CampusFix v1.0:

| Issue ID | Topic | Approved Resolution | Status |
|---|---|---|---|
| **OI-01** | **Technician Reassignment Notifications** | On reassignment (updating the single `ASSIGNMENTS` record in place), notify both the newly assigned Technician and the previously assigned Technician (that they have been unassigned), without duplicate notifications, while preserving completion reports and status history. | `[Resolved — Approved v1.0]` |
| **OI-02** | **Completion Report Review & Rework** | Extended `COMPLETION_REPORTS` with `review_status` (`VARCHAR(20) NOT NULL DEFAULT 'PENDING'`; values `PENDING`, `APPROVED`, `REWORK_REQUESTED`), `review_remark` (`TEXT NULL`), `reviewed_by_admin_id` (`INT UNSIGNED NULL FK → USERS.id ON DELETE RESTRICT`), and `reviewed_at` (`DATETIME NULL`). Approval sets `APPROVED` + `COMPLETED`; rework sets `REWORK_REQUESTED` with mandatory `review_remark`, keeps `ASSIGNED_IN_PROGRESS`, and notifies the currently assigned Technician. | `[Resolved — Approved v1.0]` |
| **OI-03** | **Foreign Key `ON DELETE` for `COMPLETION_REPORTS` & `COMPLAINT_STATUS_HISTORY`** | Confirmed `ON DELETE RESTRICT` for `COMPLETION_REPORTS.technician_id → USERS.id` (and `reviewed_by_admin_id → USERS.id`) and `COMPLAINT_STATUS_HISTORY.changed_by_user_id → USERS.id`, aligned with user soft deletion and audit preservation. | `[Resolved — Approved v1.0]` |
| **OI-04** | **Soft-Deleted User Email Reservation** | Soft-deleted users' email addresses remain permanently reserved (`USERS.email` retains `UNIQUE`; no email reuse after soft deletion and no separate email-management table). | `[Resolved — Approved v1.0]` |
| **OI-05** | **Authentication Wireframes & Logout UI** | Removed `Remember me` and `Terms and Conditions` checkboxes from `01_Authentication_Wireframes.puml`, retained `Confirm Password` on registration, and added a visible `[ LOGOUT ]` option in the Account/Settings area for Reporter, Admin, and Technician (`02_`–`04_`). | `[Resolved — Approved v1.0]` |
| **OI-06** | **Reporter Dashboard `Closed` Count** | Added `Closed` complaint count card to the Reporter dashboard (`02_Reporter_Wireframes.puml`), displaying Total, Under Review, In Progress, Completed, and Closed. | `[Resolved — Approved v1.0]` |
| **OI-07** | **Local Draft Isolation (`userId`)** | Added `userId` to Android SQLite `ComplaintDraft`; all draft CRUD and search operations are scoped to the currently authenticated Reporter so switching accounts on the same device never exposes another Reporter's drafts (local SQLite only; no Room; no cloud sync). | `[Resolved — Approved v1.0]` |
| **OI-08** | **Finalized Field Lengths & REST Routes** | Finalized `USERS.name VARCHAR(150)`, `USERS.email VARCHAR(191)`, `COMPLAINTS.title VARCHAR(200)`, `COMPLAINTS.location VARCHAR(200)`, `NOTIFICATIONS.title VARCHAR(150)`, and locked the shared `/api/v1/users`, `/api/v1/complaints`, `/api/v1/complaints/{id}/assign`, and `/api/v1/technician/tasks` routes. | `[Resolved — Approved v1.0]` |

### 20.2 Key Assumptions
- **`[Assumption]`** CampusFix v1.0 UI and documentation are written in English; UMY campus buildings/rooms are entered as free-text locations by Reporters/Admins.
- **`[Assumption]`** Android devices testing against local XAMPP over LAN target Android SDK levels compatible with Jetpack Compose and Keystore encrypted storage.
- **`[Assumption]`** Local MySQL backups (`mysqldump` / phpMyAdmin) and filesystem copies of `storage/uploads/` suffice for v1.0 recovery during academic demonstration.

---

## 21. Document Revision History

| Version | Date | Author | Summary of Changes |
|---|---|---|---|
| 0.1 | 2026-12-01 | Project Team | Initial architecture, ERD, use case, lifecycle, sequence, and wireframe diagrams (`docs/`). |
| 0.2 | 2026-12-03 | Project Team | Populated Completion Report (`3_`) and Notification (`7_`) sequence diagrams. |
| 0.3 | 2026-12-04 | Backend Lead | Conducted pre-SRS documentation audit; introduced 6 predefined complaint categories (`COMPLAINT_CATEGORIES`), `ON DELETE RESTRICT`, authenticated `GET /api/v1/categories`, offline category caching & pre-sync blocking, combined `AND` filtering, and resolved `INC-01` (out-of-band Admin provisioning). |
| 1.0-baseline | 2026-12-04 | Backend Lead | Consolidated all 8 newly approved decision groups (JWT + hashed refresh tokens, canonical roles/statuses, status history, notifications + `read_at`, multiple completion reports + rework, private authenticated image storage, FK/deletion policies + indexes, NFRs + backup) and local XAMPP/LAN deployment scope across diagrams/docs and created authoritative `docs/CAMPUSFIX_SRS_BASELINE.md`. |
| 1.1-baseline | 2026-12-04 | Backend Lead | Applied project-owner resolutions for `OI-01` through `OI-08`, plus JWT logout and active-assignment transaction/locking clarifications across ERD, Class Diagram, Lifecycle, Sequences, Wireframes, `README.md`, `docs/ROADMAP.md`, and `docs/CAMPUSFIX_SRS_BASELINE.md`. |
