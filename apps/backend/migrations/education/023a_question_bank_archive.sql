-- The Activity backfill reads this field even when Activity was installed before Education.
ALTER TABLE education.question_bank ADD COLUMN IF NOT EXISTS archived_at timestamptz;
