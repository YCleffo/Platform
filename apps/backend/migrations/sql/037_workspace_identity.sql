-- Reserved identity provider for browser sign-in from a trusted Platform installation.
-- A conflicting custom provider or role must not acquire these privileges.
INSERT INTO core.auth_providers (code, protocol, display_name, enabled, allow_login, allow_registration)
VALUES ('platform', 'workspace', 'Platform', true, true, true);

INSERT INTO core.roles (code, name, description, is_system, is_protected)
VALUES ('core.member', 'Platform member', 'Personal workspace without administrative privileges', true, true);
