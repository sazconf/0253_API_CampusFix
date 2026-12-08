CREATE TABLE assignments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    complaint_id INT UNSIGNED NOT NULL,
    technician_id INT UNSIGNED NOT NULL,
    assigned_by_admin_id INT UNSIGNED NOT NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_assignments_complaint_id (complaint_id),
    INDEX idx_assignments_technician_id (technician_id),
    INDEX idx_assignments_assigned_by_admin_id (assigned_by_admin_id),
    CONSTRAINT fk_assignments_complaint_id FOREIGN KEY (complaint_id) REFERENCES complaints (id) ON DELETE CASCADE,
    CONSTRAINT fk_assignments_technician_id FOREIGN KEY (technician_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_assignments_assigned_by_admin_id FOREIGN KEY (assigned_by_admin_id) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
