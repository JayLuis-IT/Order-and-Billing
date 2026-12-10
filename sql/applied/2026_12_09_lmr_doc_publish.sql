-- 2026_12_09_lmr_doc_publish.sql
-- LMR Procedure library: publish flag for PDF documents.
-- Every upload starts UNPUBLISHED (is_published = 0). When a version is
-- approved, it can be ticked to Published. Publishing a document in a folder
-- automatically unpublishes its siblings so only one published version exists
-- per folder. Old versions stay as unpublished history (soft-delete keeps them).

ALTER TABLE rnd_lmr_documents
    ADD COLUMN is_published TINYINT(1) NOT NULL DEFAULT 0 AFTER version;
