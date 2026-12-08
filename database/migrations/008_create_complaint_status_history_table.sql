CREATE TABLE complaint_status_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    complaint_id INT UNSIGNED NOT NULL,
    changed_by_user_id INT UNSIGNED NOT NULL,
    old_status VARCHAR(30) NULL DEFAULT NULL,
    new_status VARCHAR(30) NOT NULL,
    remark TEXT NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_complaint_status_history_complaint_id (complaint_id),
    INDEX idx_complaint_status_history_changed_by_user_id (changed_by_user_id),
    INDEX idx_complaint_status_history_new_status (new_status),
    INDEX idx_complaint_status_history_created_at (created_at),
    CONSTRAINT fk_complaint_status_history_complaint_id FOREIGN KEY (complaint_id) REFERENCES complaints (id) ON DELETE CASCADE,
    CONSTRAINT fk_complaint_status_history_changed_by_user_id FOREIGN KEY (changed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT chk_complaint_status_history_old_status CHECK (
        old_status IS NULL
        OR old_status IN ('UNDER_REVIEW', 'ASSIGNED_IN_PROGRESS', 'COMPLETED', 'CLOSED')
    ),
    CONSTRAINT chk_complaint_status_history_new_status CHECK (
        new_status IN ('UNDER_REVIEW', 'ASSIGNED_IN_PROGRESS', 'COMPLETED', 'CLOSED')
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
