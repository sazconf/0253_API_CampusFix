CREATE TABLE complaints (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reporter_id INT UNSIGNED NULL DEFAULT NULL,
    created_by_admin_id INT UNSIGNED NULL DEFAULT NULL,
    category_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    location VARCHAR(200) NOT NULL,
    photo_path VARCHAR(255) NULL DEFAULT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'UNDER_REVIEW',
    admin_closure_remark TEXT NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_complaints_reporter_id (reporter_id),
    INDEX idx_complaints_created_by_admin_id (created_by_admin_id),
    INDEX idx_complaints_category_id (category_id),
    INDEX idx_complaints_status (status),
    INDEX idx_complaints_title (title),
    INDEX idx_complaints_location (location),
    INDEX idx_complaints_created_at (created_at),
    CONSTRAINT fk_complaints_reporter_id FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_complaints_created_by_admin_id FOREIGN KEY (created_by_admin_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_complaints_category_id FOREIGN KEY (category_id) REFERENCES complaint_categories (id) ON DELETE RESTRICT,
    CONSTRAINT chk_complaints_status CHECK (status IN ('UNDER_REVIEW', 'ASSIGNED_IN_PROGRESS', 'COMPLETED', 'CLOSED')),
    CONSTRAINT chk_complaints_creator_xor CHECK (
        (reporter_id IS NOT NULL AND created_by_admin_id IS NULL)
        OR (reporter_id IS NULL AND created_by_admin_id IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
