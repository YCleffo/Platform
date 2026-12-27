ALTER TABLE workspace.trash_items
    ALTER COLUMN deleted_by_account_id DROP NOT NULL,
    ADD CONSTRAINT trash_erased_actor CHECK (
        deleted_by_account_id IS NOT NULL OR
        (deleted_by_person_id IS NULL AND
         ((payload->>'trashScope' IS NOT DISTINCT FROM 'organization')
          OR (title = '' AND subtitle = '' AND metadata = '{}'::jsonb AND payload = '{}'::jsonb)))
    );
