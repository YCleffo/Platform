CREATE TABLE education.group_links (
    organization_id uuid NOT NULL,
    first_group_id uuid NOT NULL,
    second_group_id uuid NOT NULL,
    PRIMARY KEY (organization_id, first_group_id, second_group_id),
    CHECK (first_group_id < second_group_id),
    FOREIGN KEY (first_group_id, organization_id) REFERENCES education.groups (id, organization_id) ON DELETE CASCADE,
    FOREIGN KEY (second_group_id, organization_id) REFERENCES education.groups (id, organization_id) ON DELETE CASCADE
);

CREATE INDEX group_links_second_group ON education.group_links (organization_id, second_group_id, first_group_id);
