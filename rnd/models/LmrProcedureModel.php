<?php
/**
 * LMR Procedure document library (R&D module).
 *
 * Google Drive / file-explorer style storage of LMR procedure PDFs:
 * rnd_lmr_folders (hierarchy, self-referencing parent_id)
 * rnd_lmr_documents (PDFs linked to folder_id)
 *
 * Physical files live in uploads/lmr_procedures/.
 */
namespace App\Models;

use App\Core\BaseModel;

class LmrProcedureModel {
    const UPLOAD_DIR = 'uploads/lmr_procedures';
    const MAX_FILE_BYTES = 20971520; // 20 MB

    private static function uploadPath() {
        return BASE_PATH . self::UPLOAD_DIR . DIRECTORY_SEPARATOR;
    }

    // ─── Folders ───────────────────────────────────────────────

    public function getFolder($id) {
        $stmt = BaseModel::getConnection()->prepare(
            "SELECT f.*, u.full_name AS creator_name
             FROM rnd_lmr_folders f
             LEFT JOIN users u ON u.user_id = f.created_by
             WHERE f.id = ? AND f.remove = 0"
        );
        $stmt->execute([(int) $id]);
        return $stmt->fetch();
    }

    public function getFoldersIn($parentId) {
        $stmt = BaseModel::getConnection()->prepare(
            "SELECT f.*,
                    (SELECT COUNT(*) FROM rnd_lmr_folders c WHERE c.parent_id = f.id AND c.remove = 0) AS child_count,
                    (SELECT COUNT(*) FROM rnd_lmr_documents d WHERE d.folder_id = f.id AND d.remove = 0) AS doc_count
             FROM rnd_lmr_folders f
             WHERE f.parent_id <=> ? AND f.remove = 0
             ORDER BY f.name ASC"
        );
        $stmt->execute([$parentId]);
        return $stmt->fetchAll();
    }

    public function searchFoldersIn($parentId, $search) {
        $stmt = BaseModel::getConnection()->prepare(
            "SELECT f.*,
                    (SELECT COUNT(*) FROM rnd_lmr_folders c WHERE c.parent_id = f.id AND c.remove = 0) AS child_count,
                    (SELECT COUNT(*) FROM rnd_lmr_documents d WHERE d.folder_id = f.id AND d.remove = 0) AS doc_count
             FROM rnd_lmr_folders f
             WHERE f.parent_id <=> ? AND f.remove = 0
               AND (f.name LIKE ? OR f.notes LIKE ?)
             ORDER BY f.name ASC"
        );
        $like = '%' . $search . '%';
        $stmt->execute([$parentId, $like, $like]);
        return $stmt->fetchAll();
    }

    public function createFolder($name, $notes, $parentId, $userId) {
        $stmt = BaseModel::getConnection()->prepare(
            "INSERT INTO rnd_lmr_folders (parent_id, name, notes, created_by) VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$parentId !== null ? (int) $parentId : null, $name, $notes !== '' ? $notes : null, (int) $userId]);
        return (int) BaseModel::getConnection()->lastInsertId();
    }

    public function renameFolder($id, $name, $notes) {
        $stmt = BaseModel::getConnection()->prepare(
            "UPDATE rnd_lmr_folders SET name = ?, notes = ? WHERE id = ? AND remove = 0"
        );
        return $stmt->execute([$name, $notes !== '' ? $notes : null, (int) $id]);
    }

    /**
     * Recursive soft delete. Soft-deletes every descendant folder and its
     * documents, and unlinks the physical PDFs (cleanup on disk).
     */
    public function deleteFolderRecursive($id) {
        $id = (int) $id;
        // Delete documents inside this folder (DB + disk)
        $docStmt = BaseModel::getConnection()->prepare(
            "SELECT id, stored_path FROM rnd_lmr_documents WHERE folder_id = ? AND remove = 0"
        );
        $docStmt->execute([$id]);
        foreach ($docStmt->fetchAll() as $doc) {
            $this->unlinkPhysical($doc['stored_path']);
            BaseModel::getConnection()->prepare("UPDATE rnd_lmr_documents SET remove = 1 WHERE id = ?")->execute([$doc['id']]);
        }
        // Recurse into children first
        $childStmt = BaseModel::getConnection()->prepare(
            "SELECT id FROM rnd_lmr_folders WHERE parent_id = ? AND remove = 0"
        );
        $childStmt->execute([$id]);
        foreach ($childStmt->fetchAll() as $child) {
            $this->deleteFolderRecursive($child['id']);
        }
        BaseModel::getConnection()->prepare("UPDATE rnd_lmr_folders SET remove = 1 WHERE id = ?")->execute([$id]);
        return true;
    }

    // ─── Documents (PDFs) ──────────────────────────────────────

    public function getDocument($id) {
        $stmt = BaseModel::getConnection()->prepare(
            "SELECT d.*, u.full_name AS uploader_name
             FROM rnd_lmr_documents d
             LEFT JOIN users u ON u.user_id = d.uploaded_by
             WHERE d.id = ? AND d.remove = 0"
        );
        $stmt->execute([(int) $id]);
        return $stmt->fetch();
    }

    public function getDocumentsIn($folderId) {
        $stmt = BaseModel::getConnection()->prepare(
            "SELECT d.*, u.full_name AS uploader_name
             FROM rnd_lmr_documents d
             LEFT JOIN users u ON u.user_id = d.uploaded_by
             WHERE d.folder_id = ? AND d.remove = 0
             ORDER BY d.created_at DESC"
        );
        $stmt->execute([(int) $folderId]);
        return $stmt->fetchAll();
    }

    public function searchDocumentsIn($folderId, $search) {
        $stmt = BaseModel::getConnection()->prepare(
            "SELECT d.*, u.full_name AS uploader_name
             FROM rnd_lmr_documents d
             LEFT JOIN users u ON u.user_id = d.uploaded_by
             WHERE d.folder_id = ? AND d.remove = 0
               AND (d.original_name LIKE ? OR d.version LIKE ? OR d.notes LIKE ?)
             ORDER BY d.created_at DESC"
        );
        $like = '%' . $search . '%';
        $stmt->execute([(int) $folderId, $like, $like, $like]);
        return $stmt->fetchAll();
    }

    /**
     * Validate + store an uploaded PDF in the target folder.
     * Returns [ok => bool, message => string, documentId => int|null].
     */
    public function upload($folderId, $file, $version, $notes, $userId) {
        $folderId = (int) $folderId;
        if ($folderId <= 0 || !$this->getFolder($folderId)) {
            return ['ok' => false, 'message' => 'Target folder not found.'];
        }
        if (!isset($file['error']) || is_array($file['error'])) {
            return ['ok' => false, 'message' => 'Invalid upload payload.'];
        }
        if ($file['error'] === UPLOAD_ERR_NO_FILE) {
            return ['ok' => false, 'message' => 'Please choose a PDF file to upload.'];
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'message' => 'Upload failed (error code ' . $file['error'] . ').'];
        }
        if ($file['size'] <= 0 || $file['size'] > self::MAX_FILE_BYTES) {
            return ['ok' => false, 'message' => 'File must be between 1 byte and 20 MB.'];
        }
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            return ['ok' => false, 'message' => 'Only .pdf files are allowed.'];
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if ($mime !== 'application/pdf') {
            return ['ok' => false, 'message' => 'The selected file is not a valid PDF.'];
        }

        if (!is_dir(self::uploadPath()) && !mkdir(self::uploadPath(), 0775, true)) {
            return ['ok' => false, 'message' => 'Could not create the procedures directory on disk.'];
        }

        $originalName = substr(basename($file['name']), 0, 255);
        $storedName = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.pdf';
        $relPath = self::UPLOAD_DIR . '/' . $storedName;
        $dest = self::uploadPath() . $storedName;

        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            return ['ok' => false, 'message' => 'Could not save the file on disk.'];
        }

        $stmt = BaseModel::getConnection()->prepare(
            "INSERT INTO rnd_lmr_documents (folder_id, original_name, stored_path, version, notes, uploaded_by, file_size)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $folderId,
            $originalName,
            $relPath,
            $version !== '' ? $version : null,
            $notes !== '' ? $notes : null,
            (int) $userId,
            (int) $file['size'],
        ]);
        return ['ok' => true, 'message' => 'PDF uploaded successfully.', 'documentId' => (int) BaseModel::getConnection()->lastInsertId()];
    }

    public function renameDocument($id, $originalName, $version, $notes) {
        $stmt = BaseModel::getConnection()->prepare(
            "UPDATE rnd_lmr_documents SET original_name = ?, version = ?, notes = ? WHERE id = ? AND remove = 0"
        );
        return $stmt->execute([substr($originalName, 0, 255), $version !== '' ? $version : null, $notes !== '' ? $notes : null, (int) $id]);
    }

    /**
     * Publish / unpublish a document. Publishing one document unpublishes its
     * siblings in the same folder so only one approved version is live; old
     * versions stay as unpublished history (never removed).
     */
    public function setPublished($id, $published) {
        $doc = $this->getDocument($id);
        if (!$doc) return ['ok' => false, 'message' => 'File not found.'];
        $published = $published ? 1 : 0;
        $stmt = BaseModel::getConnection()->prepare(
            "UPDATE rnd_lmr_documents SET is_published = ? WHERE id = ? AND remove = 0"
        );
        $stmt->execute([$published, (int) $id]);
        if ($published) {
            BaseModel::getConnection()->prepare(
                "UPDATE rnd_lmr_documents SET is_published = 0
                 WHERE folder_id = ? AND id <> ? AND remove = 0 AND is_published = 1"
            )->execute([(int) $doc['folder_id'], (int) $id]);
        }
        return ['ok' => true, 'message' => $published ? 'Document published (other versions in this folder are now unpublished history).' : 'Document unpublished.', 'doc' => $doc];
    }

    public function deleteDocument($id) {
        $doc = $this->getDocument($id);
        if (!$doc) return false;
        $this->unlinkPhysical($doc['stored_path']);
        $stmt = BaseModel::getConnection()->prepare("UPDATE rnd_lmr_documents SET remove = 1 WHERE id = ?");
        return $stmt->execute([(int) $id]);
    }

    private function unlinkPhysical($relPath) {
        // Guard against path traversal — file must live under our upload dir.
        $real = realpath(BASE_PATH . $relPath);
        $base = realpath(BASE_PATH . self::UPLOAD_DIR);
        if ($real && $base && strpos($real, $base) === 0 && is_file($real)) {
            @unlink($real);
        }
    }

    // ─── Breadcrumbs ───────────────────────────────────────────

    /** Returns [ ['id' => root(null), 'name' => 'LMR Procedures'], ... ] leaf-first parents. */
    public function getBreadcrumbs($folderId) {
        $chain = [];
        $id = $folderId !== null ? (int) $folderId : null;
        $guard = 0;
        while ($id !== null && $guard++ < 50) {
            $folder = $this->getFolder($id);
            if (!$folder) break;
            $chain[] = ['id' => (int) $folder['id'], 'name' => $folder['name']];
            $id = $folder['parent_id'] !== null ? (int) $folder['parent_id'] : null;
        }
        $chain[] = ['id' => null, 'name' => 'LMR Procedures'];
        return array_reverse($chain);
    }
}
