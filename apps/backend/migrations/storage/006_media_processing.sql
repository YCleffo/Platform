-- ============================================================================
-- 006 — Media processing runtime
-- Separates verified storage state (media.assets.status) from derived media
-- processing state, and adds the durable queue consumed by the Media Worker.
-- Originals remain untouched; every derivative is a separate S3 object.
-- ============================================================================

ALTER TABLE media.assets
    ADD COLUMN IF NOT EXISTS media_state varchar(16) NOT NULL DEFAULT 'NONE'
        CHECK (media_state IN ('NONE', 'PENDING', 'PROCESSING', 'READY', 'FAILED', 'CANCELLED')),
    ADD COLUMN IF NOT EXISTS media_error varchar(64),
    ADD COLUMN IF NOT EXISTS processed_at timestamptz,
    ADD COLUMN IF NOT EXISTS media_profile_version integer NOT NULL DEFAULT 0
        CHECK (media_profile_version >= 0),
    ADD COLUMN IF NOT EXISTS probe jsonb NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(probe) = 'object');

CREATE INDEX IF NOT EXISTS media_assets_processing
    ON media.assets(media_state, updated_at)
    WHERE media_state IN ('PENDING', 'PROCESSING');

ALTER TABLE media.variants
    ADD COLUMN IF NOT EXISTS profile varchar(64) NOT NULL DEFAULT 'legacy',
    ADD COLUMN IF NOT EXISTS profile_version integer NOT NULL DEFAULT 0
        CHECK (profile_version >= 0),
    ADD COLUMN IF NOT EXISTS sha256 char(64),
    ADD COLUMN IF NOT EXISTS duration_seconds numeric(10,2),
    ADD COLUMN IF NOT EXISTS state varchar(16) NOT NULL DEFAULT 'READY'
        CHECK (state IN ('PENDING', 'READY', 'FAILED'));

CREATE INDEX IF NOT EXISTS media_variants_profile
    ON media.variants(asset_id, profile, profile_version);

CREATE TABLE IF NOT EXISTS media.processing_jobs (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    asset_id uuid NOT NULL REFERENCES media.assets(id) ON DELETE CASCADE,
    profile varchar(64) NOT NULL DEFAULT 'canonical'
        CHECK (btrim(profile) <> ''),
    profile_version integer NOT NULL DEFAULT 1 CHECK (profile_version >= 1),
    state varchar(16) NOT NULL DEFAULT 'PENDING'
        CHECK (state IN ('PENDING', 'RUNNING', 'READY', 'FAILED', 'CANCELLED')),
    attempt_count integer NOT NULL DEFAULT 0 CHECK (attempt_count >= 0),
    max_attempts integer NOT NULL DEFAULT 3 CHECK (max_attempts BETWEEN 1 AND 10),
    available_at timestamptz NOT NULL DEFAULT now(),
    lease_expires_at timestamptz,
    worker_id varchar(128),
    started_at timestamptz,
    finished_at timestamptz,
    error_code varchar(64),
    error_detail varchar(512),
    progress smallint NOT NULL DEFAULT 0 CHECK (progress BETWEEN 0 AND 100),
    result jsonb NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(result) = 'object'),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (asset_id, profile),
    CHECK (state <> 'RUNNING' OR lease_expires_at IS NOT NULL)
);

CREATE INDEX IF NOT EXISTS media_processing_jobs_claim
    ON media.processing_jobs(state, available_at, id)
    WHERE state IN ('PENDING', 'RUNNING');
CREATE INDEX IF NOT EXISTS media_processing_jobs_asset
    ON media.processing_jobs(asset_id, created_at DESC);
CREATE INDEX IF NOT EXISTS media_processing_jobs_lease
    ON media.processing_jobs(lease_expires_at)
    WHERE state = 'RUNNING';

INSERT INTO core.modules(code, name, description, version, enabled) VALUES
    ('media', 'Media Foundation', 'Reusable media assets, processing pipelines, voice and video notes', '1.0.0', false)
    ON CONFLICT(code) DO NOTHING;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT USAGE ON SCHEMA media TO platform_core_runtime;
        GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA media TO platform_core_runtime;
        GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA media TO platform_core_runtime;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_maintenance') THEN
        GRANT USAGE, CREATE ON SCHEMA media TO platform_core_maintenance;
        GRANT ALL PRIVILEGES ON ALL TABLES IN SCHEMA media TO platform_core_maintenance;
        GRANT ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA media TO platform_core_maintenance;
    END IF;
END $$;
