-- 2026_12_02_lmr_procedures.sql
-- R&D "LMR Procedure" tab: file-explorer folders + PDF document storage.
--
-- rnd_lmr_folders : nested folder hierarchy (parent_id self-reference)
-- rnd_lmr_documents : PDF files linked to a folder, version/revision notes

CREATE TABLE IF NOT EXISTS rnd_lmr_folders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    parent_id INT NULL,
    name VARCHAR(150) NOT NULL,
    notes TEXT NULL,
    created_by INT NOT NULL,
    remove TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_lmr_folder_parent FOREIGN KEY (parent_id) REFERENCES rnd_lmr_folders(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rnd_lmr_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    folder_id INT NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_path VARCHAR(255) NOT NULL,
    version VARCHAR(50) NULL,
    notes TEXT NULL,
    uploaded_by INT NOT NULL,
    file_size INT NOT NULL DEFAULT 0,
    remove TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_lmr_doc_folder FOREIGN KEY (folder_id) REFERENCES rnd_lmr_folders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_lmr_doc_folder ON rnd_lmr_documents (folder_id);
