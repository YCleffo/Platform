ALTER TABLE core.privacy_collection_notices
    ADD COLUMN legal_basis_code varchar(120),
    ADD COLUMN document_version varchar(120),
    ADD COLUMN document_sha256 bytea,
    ADD COLUMN document_text text,
    ADD CONSTRAINT collection_notice_basis CHECK (
        legal_basis_code IS NULL OR legal_basis_code ~ '^[a-z0-9]+([._-][a-z0-9]+)*$'
    ),
    ADD CONSTRAINT collection_notice_document CHECK (
        (document_version IS NULL AND document_sha256 IS NULL AND document_text IS NULL)
        OR (notice_required AND legal_basis_code IS NOT NULL
            AND document_version IS NOT NULL AND length(btrim(document_version)) > 0
            AND document_sha256 IS NOT NULL AND octet_length(document_sha256) = 32
            AND document_text IS NOT NULL AND length(btrim(document_text)) > 0
            AND document_sha256 = sha256(convert_to(document_text, 'UTF8')))
    );

CREATE INDEX privacy_collection_notices_pending_idx ON core.privacy_collection_notices(subject_person_id, collected_at, id)
    WHERE notice_required AND notice_issued_at IS NULL AND document_sha256 IS NOT NULL;
