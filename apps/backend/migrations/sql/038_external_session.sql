-- An external sign-in remains valid only while its issuing browser session is active.
ALTER TABLE core.auth_sessions
    ADD COLUMN external_session_ref varchar(160),
    ADD CONSTRAINT chk_auth_sessions_external_session CHECK (
        (split_part(authentication_method, '+', 1) = 'workspace'
            AND external_session_ref IS NOT NULL AND length(btrim(external_session_ref)) > 0)
        OR (split_part(authentication_method, '+', 1) <> 'workspace' AND external_session_ref IS NULL)
    );
