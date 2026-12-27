-- Evidence only exists for a first single-grapheme draft received under the attempt lock.
-- Existing results are retained, and no observation is inferred from a running clock.
ALTER TABLE activity.attempts
    ADD COLUMN typing_first_key_observed boolean NOT NULL DEFAULT false,
    ADD CONSTRAINT attempts_typing_observation_check
        CHECK (NOT typing_first_key_observed OR typing_started_at IS NOT NULL);
