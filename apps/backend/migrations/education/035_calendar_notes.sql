ALTER TABLE education.events
    DROP CONSTRAINT events_kind_check,
    ADD CONSTRAINT events_kind_check CHECK (kind IN ('meeting', 'birthday', 'other', 'note')),
    ADD COLUMN note_text varchar(4000) NOT NULL DEFAULT '',
    ADD CONSTRAINT events_note_text_check CHECK (kind = 'note' OR note_text = '');
