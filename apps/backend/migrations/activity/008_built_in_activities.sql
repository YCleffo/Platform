-- Built-in catalogue entries are created by the product, not by the person who opened them first.
ALTER TABLE activity.items ALTER COLUMN author_person_id DROP NOT NULL;

ALTER TABLE activity.items DROP CONSTRAINT IF EXISTS items_built_in_author_check;
ALTER TABLE activity.items ADD CONSTRAINT items_built_in_author_check
    CHECK (author_person_id IS NOT NULL OR author_account_id IS NULL);

COMMENT ON COLUMN activity.items.author_person_id IS
    'Person who authored the activity; NULL for a built-in catalogue entry.';

-- Only rows that still equal, attribute by attribute, what the bootstrap wrote lose their author.
-- versions.created_by_person_id grants no rights and keeps the record of who triggered the creation.
WITH defaults (plugin_code, title, catalog_description, homework_description, category, config, time_limit_seconds, catalog_passing) AS (
    VALUES
        ('platform-typing', 'Typing Arena', 'Universal Monkeytype-grade touch typing trainer', 'Canonical Typing Arena 4.0 activity', 'typing',
         '{"mode":"words","submode":"time","timeLimitSeconds":60,"wordCount":30,"difficulty":1,"targetWpm":0,"minAccuracy":85,"language":"en","punctuation":false,"numbers":false,"customText":"","revealAnswersPolicy":"immediate"}'::jsonb,
         60, 85),
        ('platform-math-sprint', 'Math Sprint', 'Canonical Math Sprint activity', 'Canonical Math Sprint activity', 'math',
         '{"operations":["add","sub","mul"],"difficulty":1,"questionCount":15,"timeLimitSeconds":90,"revealAnswersPolicy":"immediate"}'::jsonb,
         90, 65),
        ('platform-logic', 'Logic & Patterns Lab', 'Canonical Logic & Patterns Lab activity', 'Canonical Logic & Patterns Lab activity', 'logic',
         '{"rounds":8,"difficulty":1,"language":"en","minAccuracy":70,"revealAnswersPolicy":"immediate"}'::jsonb,
         NULL, 70),
        ('platform-logic', 'Logic & Patterns Lab', 'Canonical Logic & Patterns Lab activity', 'Canonical Logic & Patterns Lab activity', 'logic',
         '{"rounds":8,"difficulty":1,"revealAnswersPolicy":"immediate"}'::jsonb,
         NULL, 65),
        ('platform-memory', 'Memory & Flashcards Studio', 'Canonical Memory & Flashcards Studio activity', 'Canonical Memory & Flashcards Studio activity', 'memory',
         '{"mode":"grid","gridSize":4,"rounds":5,"difficulty":1,"previewMs":1800,"revealAnswersPolicy":"immediate"}'::jsonb,
         NULL, 65),
        ('platform-cps', 'CPS', '', 'Canonical CPS activity', 'cps',
         '{"mode":"time","target":5,"revealAnswersPolicy":"immediate"}'::jsonb,
         NULL, 65),
        ('platform-assessment', 'Assessment Studio 2.0', 'Canonical Assessment Studio 2.0 activity', 'Canonical Assessment Studio 2.0 activity', 'assessment',
         '{"timeLimitSeconds":null,"passingScorePercent":60,"shuffleQuestions":false,"shuffleOptions":false,"partialCredit":true,"revealAnswersPolicy":"after_grading"}'::jsonb,
         NULL, 65),
        ('platform-quiz', 'Quiz', 'Canonical Quiz activity', 'Canonical Quiz activity', 'quiz',
         '{"shuffleOptions":true,"openPractice":true,"revealAnswersPolicy":"immediate"}'::jsonb,
         NULL, 65)
), bootstrap (plugin_code, title, description, tags, config, time_limit_seconds, passing_score_percent) AS (
    SELECT plugin_code, title, catalog_description, jsonb_build_array(category, plugin_code), config, time_limit_seconds, catalog_passing
      FROM defaults
    UNION
    SELECT plugin_code, title, catalog_description, '["typing","arena"]'::jsonb, config, time_limit_seconds, catalog_passing
      FROM defaults WHERE plugin_code = 'platform-typing'
    UNION
    SELECT plugin_code, title, homework_description, '[]'::jsonb, config || '{"revealAnswersPolicy":"immediate"}'::jsonb, time_limit_seconds, 65
      FROM defaults
)
UPDATE activity.items i
   SET author_person_id = NULL, author_account_id = NULL
  FROM activity.versions v, bootstrap b
 WHERE v.activity_id = i.id
   AND i.author_person_id IS NOT NULL
   AND i.source_legacy_type IS NULL
   AND i.active_version_id = v.id
   AND i.visibility = 'public_catalog'
   AND i.plugin_code = b.plugin_code
   AND i.title = b.title
   AND i.description = b.description
   AND i.tags = b.tags
   AND v.version_number = 1
   AND v.title = b.title
   AND v.instructions = ''
   AND v.config = b.config
   AND v.content = '{}'::jsonb
   AND v.scoring_rules = '{}'::jsonb
   AND v.time_limit_seconds IS NOT DISTINCT FROM b.time_limit_seconds
   AND v.max_attempts = 0
   AND v.passing_score_percent = b.passing_score_percent
   AND v.grading_policy = 'highest'
   AND v.reveal_answers_policy = 'immediate'
   AND v.auto_publish_results
   AND v.created_by_person_id = i.author_person_id
   AND v.created_at = i.created_at
   AND NOT EXISTS (SELECT 1 FROM activity.versions other WHERE other.activity_id = i.id AND other.id <> v.id);
