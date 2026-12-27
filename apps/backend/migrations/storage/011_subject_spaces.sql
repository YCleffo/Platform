-- The subject inventory and scheduled retention both seek the next resource of one person.
CREATE INDEX spaces_subject_resource ON storage.spaces (subject_person_id, id)
    WHERE subject_person_id IS NOT NULL;
