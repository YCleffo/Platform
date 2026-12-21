-- Only folders the owner explicitly creates are persisted here.
-- File placement remains on media.assets and can imply additional ancestors.
CREATE TABLE media.folders (
    organization_id uuid NOT NULL REFERENCES core.organizations(id) ON DELETE CASCADE,
    owner_person_id uuid NOT NULL REFERENCES core.persons(id) ON DELETE CASCADE,
    folder_path varchar(500) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (organization_id, owner_person_id, folder_path),
    CONSTRAINT media_folder_path_canonical CHECK (
        folder_path <> ''
        AND folder_path = btrim(folder_path, '/')
        AND strpos(folder_path, '//') = 0
        AND strpos(folder_path, chr(92)) = 0
        AND folder_path !~ '(^|/)[.]{1,2}(/|$)'
        AND folder_path !~ '(^|/)[[:space:]]|[[:space:]](/|$)|[[:cntrl:]]'
    )
);

CREATE INDEX media_folders_owner ON media.folders(owner_person_id);
