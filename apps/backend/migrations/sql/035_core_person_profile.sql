ALTER TABLE core.persons
    ADD COLUMN job_title text,
    ADD COLUMN avatar_jpeg bytea,
    ADD CONSTRAINT persons_job_title_nonempty CHECK (
        job_title IS NULL OR (char_length(job_title) BETWEEN 1 AND 120 AND job_title = btrim(job_title))
    ),
    ADD CONSTRAINT persons_avatar_jpeg_bounded CHECK (
        avatar_jpeg IS NULL OR (
            octet_length(avatar_jpeg) BETWEEN 4 AND 131072
            AND substring(avatar_jpeg FOR 3) = decode('ffd8ff', 'hex')
            AND substring(avatar_jpeg FROM octet_length(avatar_jpeg) - 1) = decode('ffd9', 'hex')
        )
    );
