<?php /** R&D — LMR Procedure library: Google Drive style folder/file explorer. */ ?>
<style>
    .lmr-crumb a { text-decoration: none; color: #64748b; }
    .lmr-crumb a:hover { text-decoration: underline; color: #0d6efd; }
    .lmr-item-icon { font-size: 1.6rem; }
    .lmr-row { cursor: default; }
    .lmr-row .row-actions { opacity: 0; transition: opacity .15s; }
    .lmr-row:hover .row-actions { opacity: 1; }
    .lmr-folder-name { cursor: pointer; }
    .lmr-empty { color: #94a3b8; }
    .lmr-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 12px; }
    .lmr-card { border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px; background: #fff; position: relative; height: 100%; }
    .lmr-card:hover { border-color: #93c5fd; box-shadow: 0 2px 8px rgba(0,0,0,.06); }
    .lmr-card .lmr-name { font-weight: 600; font-size: .875rem; word-break: break-word; }
    .lmr-card .lmr-meta { font-size: .72rem; color: #64748b; }
    .lmr-card.lmr-published { border-color: #86efac; }
    .lmr-card.lmr-published:hover { border-color: #22c55e; box-shadow: 0 2px 8px rgba(34,197,94,.12); }
    .lmr-pub-badge { font-size: .65rem; }
    form.lmr-pub-form { display: inline; }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <nav aria-label="breadcrumb" class="lmr-crumb">
        <ol class="breadcrumb mb-0">
            <?php foreach ($breadcrumbs as $i => $crumb): ?>
                <?php if ($i < count($breadcrumbs) - 1): ?>
                    <li class="breadcrumb-item">
                        <a href="?controller=rnd&action=lmrProcedures<?= $crumb['id'] !== null ? '&folder_id=' . $crumb['id'] : '' ?>">
                            <i class="bi bi-folder2 me-1"></i><?= htmlspecialchars($crumb['name']) ?>
                        </a>
                    </li>
                <?php else: ?>
                    <li class="breadcrumb-item active"><i class="bi bi-folder2-open me-1"></i><?= htmlspecialchars($crumb['name']) ?></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ol>
    </nav>
    <div class="d-flex gap-2">
        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#newFolderModal">
            <i class="bi bi-folder-plus me-1"></i>New Folder
        </button>
        <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#uploadModal">
            <i class="bi bi-cloud-arrow-up me-1"></i>Upload PDF
        </button>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="d-flex gap-2 mb-3" style="max-width: 420px;">
            <input type="hidden" name="controller" value="rnd">
            <input type="hidden" name="action" value="lmrProcedures">
            <?php if ($folder !== null): ?><input type="hidden" name="folder_id" value="<?= (int) $folder['id'] ?>"><?php endif; ?>
            <input type="text" name="search" class="form-control form-control-sm" placeholder="Search folders and files in this folder..." value="<?= htmlspecialchars($search) ?>">
            <button class="btn btn-outline-secondary btn-sm" type="submit"><i class="bi bi-search"></i></button>
            <?php if ($search !== ''): ?><a href="?controller=rnd&action=lmrProcedures<?= $folder !== null ? '&folder_id=' . (int) $folder['id'] : '' ?>" class="btn btn-outline-secondary btn-sm" title="Clear"><i class="bi bi-x-lg"></i></a><?php endif; ?>
        </form>

        <?php if (empty($folders) && empty($documents)): ?>
            <div class="text-center py-5 lmr-empty">
                <i class="bi bi-inbox" style="font-size: 2.5rem;"></i>
                <p class="mt-2 mb-0"><?= $search !== '' ? 'No folders or files match your search.' : 'This folder is empty. Create a folder or upload a PDF.' ?></p>
            </div>
        <?php else: ?>
            <div class="lmr-grid">
                <?php foreach ($folders as $f): ?>
                    <div class="lmr-card" data-folder="<?= (int) $f['id'] ?>">
                        <div class="d-flex justify-content-between align-items-start">
                            <a class="lmr-folder-name text-decoration-none d-block" style="color: #1e293b;" href="?controller=rnd&action=lmrProcedures&folder_id=<?= (int) $f['id'] ?>" title="Open folder — <?= htmlspecialchars($f['notes'] ?? '') ?>">
                                <i class="bi bi-folder-fill lmr-item-icon me-2" style="color: #f59e0b;"></i>
                                <span class="lmr-name"><?= htmlspecialchars($f['name']) ?></span>
                            </a>
                            <div class="dropdown row-actions">
                                <button class="btn btn-sm btn-link text-secondary p-0" data-bs-toggle="dropdown"><i class="bi bi-three-dots-vertical"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><a class="dropdown-item" href="?controller=rnd&action=lmrProcedures&folder_id=<?= (int) $f['id'] ?>"><i class="bi bi-box-arrow-in-right me-2"></i>Open</a></li>
                                    <li><button class="dropdown-item" data-bs-toggle="modal" data-bs-target="#renameFolderModal<?= (int) $f['id'] ?>"><i class="bi bi-pencil me-2"></i>Rename</button></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li><button class="dropdown-item text-danger" data-bs-toggle="modal" data-bs-target="#deleteFolderModal<?= (int) $f['id'] ?>"><i class="bi bi-trash me-2"></i>Delete</button></li>
                                </ul>
                            </div>
                        </div>
                        <div class="lmr-meta mt-1">
                            <i class="bi bi-folder me-1"></i><?= (int) $f['child_count'] ?> folder(s)
                            <i class="bi bi-file-earmark-pdf ms-2 me-1"></i><?= (int) $f['doc_count'] ?> file(s)
                        </div>
                        <?php if (!empty($f['notes'])): ?><div class="lmr-meta text-truncate" title="<?= htmlspecialchars($f['notes']) ?>"><i class="bi bi-chat-left-text me-1"></i><?= htmlspecialchars($f['notes']) ?></div><?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <?php foreach ($documents as $d): ?>
                    <div class="lmr-card <?= !empty($d['is_published']) ? 'lmr-published' : '' ?>">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="d-flex align-items-center">
                                <i class="bi bi-file-earmark-pdf-fill lmr-item-icon me-2" style="color: #dc2626;"></i>
                                <div>
                                    <div class="lmr-name"><?= htmlspecialchars($d['original_name']) ?></div>
                                    <span class="badge <?= !empty($d['is_published']) ? 'bg-success' : 'bg-warning text-dark' ?> lmr-pub-badge"><?= !empty($d['is_published']) ? '<i class="bi bi-patch-check-fill me-1"></i>Published' : '<i class="bi bi-eye-slash me-1"></i>Unpublished' ?></span>
                                    <?php if (!empty($d['version'])): ?><span class="badge bg-secondary" style="font-size: .65rem;">v<?= htmlspecialchars($d['version']) ?></span><?php endif; ?>
                                </div>
                            </div>
                            <div class="dropdown row-actions">
                                <button class="btn btn-sm btn-link text-secondary p-0" data-bs-toggle="dropdown"><i class="bi bi-three-dots-vertical"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><a class="dropdown-item" target="_blank" href="?controller=rnd&action=lmrFile&doc_id=<?= (int) $d['id'] ?>&mode=preview"><i class="bi bi-eye me-2"></i>Preview / Open</a></li>
                                    <li><a class="dropdown-item" href="?controller=rnd&action=lmrFile&doc_id=<?= (int) $d['id'] ?>&mode=download"><i class="bi bi-download me-2"></i>Download</a></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li>
                                        <form class="lmr-pub-form" method="POST" action="?controller=rnd&action=lmrPublish">
                                            <input type="hidden" name="doc_id" value="<?= (int) $d['id'] ?>">
                                            <input type="hidden" name="publish" value="<?= !empty($d['is_published']) ? '0' : '1' ?>">
                                            <button type="submit" class="dropdown-item <?= !empty($d['is_published']) ? 'text-warning' : 'text-success' ?>">
                                                <i class="bi <?= !empty($d['is_published']) ? 'bi-arrow-down-circle me-2' : 'bi-patch-check me-2' ?>"></i><?= !empty($d['is_published']) ? 'Unpublish (keep as history)' : 'Publish (approved version)' ?>
                                            </button>
                                        </form>
                                    </li>
                                    <li><button class="dropdown-item" data-bs-toggle="modal" data-bs-target="#renameDocModal<?= (int) $d['id'] ?>"><i class="bi bi-pencil me-2"></i>Rename</button></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li><button class="dropdown-item text-danger" data-bs-toggle="modal" data-bs-target="#deleteDocModal<?= (int) $d['id'] ?>"><i class="bi bi-trash me-2"></i>Delete</button></li>
                                </ul>
                            </div>
                        </div>
                        <div class="lmr-meta mt-1">
                            <?= number_format($d['file_size'] / 1024, 1) ?> KB &middot; <?= date('M d, Y', strtotime($d['created_at'])) ?> &middot; <?= htmlspecialchars($d['uploader_name'] ?? '') ?>
                        </div>
                        <?php if (!empty($d['notes'])): ?><div class="lmr-meta text-truncate" title="<?= htmlspecialchars($d['notes']) ?>"><i class="bi bi-chat-left-text me-1"></i><?= htmlspecialchars($d['notes']) ?></div><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- New Folder modal -->
<div class="modal fade" id="newFolderModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="?controller=rnd&action=lmrFolderCreate">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-folder-plus me-2"></i>New Folder</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Folder Name (item code/name) <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" maxlength="150" required autofocus>
                </div>
                <div class="mb-3">
                    <label class="form-label">Notes (optional)</label>
                    <textarea name="notes" class="form-control" rows="3" placeholder="e.g. Item code, LMR procedure details..."></textarea>
                </div>
                <p class="text-muted small mb-0"><i class="bi bi-folder2 me-1"></i>Created inside: <?= htmlspecialchars(end($breadcrumbs)['name']) ?></p>
                <input type="hidden" name="parent_id" value="<?= $folder !== null ? (int) $folder['id'] : '' ?>">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check-lg me-1"></i>Create Folder</button>
            </div>
        </form>
    </div>
</div>

<!-- Upload PDF modal -->
<div class="modal fade" id="uploadModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="?controller=rnd&action=lmrUpload" enctype="multipart/form-data">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-cloud-arrow-up me-2"></i>Upload PDF</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">PDF File (.pdf only, max 20 MB) <span class="text-danger">*</span></label>
                    <input type="file" name="pdf_file" class="form-control" accept=".pdf,application/pdf" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Version / Revision (optional)</label>
                    <input type="text" name="version" class="form-control" maxlength="50" placeholder="e.g. 1.0, Rev B">
                </div>
                <div class="mb-3">
                    <label class="form-label">Notes (optional)</label>
                    <textarea name="notes" class="form-control" rows="2"></textarea>
                </div>
                <div class="alert alert-warning py-2 small mb-3"><i class="bi bi-eye-slash me-1"></i>New uploads start as <strong>Unpublished</strong>. Use <em>Publish</em> in the file menu once the version is approved — older versions stay as unpublished history.</div>
                <p class="text-muted small mb-0"><i class="bi bi-folder2 me-1"></i>Saved into: <?= htmlspecialchars(end($breadcrumbs)['name']) ?></p>
                <input type="hidden" name="folder_id" value="<?= $folder !== null ? (int) $folder['id'] : '0' ?>">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-upload me-1"></i>Upload</button>
            </div>
        </form>
    </div>
</div>

<?php if ($folder !== null): ?>
<!-- Delete current folder (root-level convenience: no) — rename/delete for subfolders handled per card below -->
<?php endif; ?>

<?php foreach ($folders as $f): ?>
<!-- Rename folder modal -->
<div class="modal fade" id="renameFolderModal<?= (int) $f['id'] ?>" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="?controller=rnd&action=lmrFolderRename">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-pencil me-2"></i>Rename Folder</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="folder_id" value="<?= (int) $f['id'] ?>">
                <div class="mb-3">
                    <label class="form-label">Folder Name</label>
                    <input type="text" name="name" class="form-control" maxlength="150" required value="<?= htmlspecialchars($f['name']) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Notes</label>
                    <textarea name="notes" class="form-control" rows="3"><?= htmlspecialchars($f['notes'] ?? '') ?></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete folder modal -->
<div class="modal fade" id="deleteFolderModal<?= (int) $f['id'] ?>" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="?controller=rnd&action=lmrFolderDelete">
            <div class="modal-header">
                <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle me-2"></i>Delete Folder</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="folder_id" value="<?= (int) $f['id'] ?>">
                <p>Delete folder <strong>"<?= htmlspecialchars($f['name']) ?>"</strong>?</p>
                <p class="text-danger small mb-0"><i class="bi bi-info-circle me-1"></i>This also permanently removes all its subfolders and PDF files (including the stored files on disk).</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-trash me-1"></i>Delete</button>
            </div>
        </form>
    </div>
</div>
<?php endforeach; ?>

<?php foreach ($documents as $d): ?>
<!-- Rename document modal -->
<div class="modal fade" id="renameDocModal<?= (int) $d['id'] ?>" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="?controller=rnd&action=lmrRename">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-pencil me-2"></i>Edit File</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="doc_id" value="<?= (int) $d['id'] ?>">
                <div class="mb-3">
                    <label class="form-label">File Name</label>
                    <input type="text" name="original_name" class="form-control" maxlength="255" required value="<?= htmlspecialchars($d['original_name']) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Version / Revision</label>
                    <input type="text" name="version" class="form-control" maxlength="50" value="<?= htmlspecialchars($d['version'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Notes</label>
                    <textarea name="notes" class="form-control" rows="3"><?= htmlspecialchars($d['notes'] ?? '') ?></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete document modal -->
<div class="modal fade" id="deleteDocModal<?= (int) $d['id'] ?>" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="?controller=rnd&action=lmrDelete">
            <div class="modal-header">
                <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle me-2"></i>Delete File</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="doc_id" value="<?= (int) $d['id'] ?>">
                <p>Delete <strong>"<?= htmlspecialchars($d['original_name']) ?>"</strong>?</p>
                <p class="text-danger small mb-0">The stored PDF will also be removed from disk. This cannot be undone.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-trash me-1"></i>Delete</button>
            </div>
        </form>
    </div>
</div>
<?php endforeach; ?>
