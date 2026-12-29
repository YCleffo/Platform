<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Activity\Infrastructure\Plugins\QuizActivityPlugin;
use App\Core\Internationalization\Application\TranslationService;

final readonly class ActivityCatalogText
{
    // Match the exact bootstrap text on authorless rows only. Keep the same projection
    // in the catalog and Workspace so a displayed description is searchable before paging.
    public const string DESCRIPTION = 'CASE WHEN i.author_person_id IS NULL THEN
        COALESCE(CAST(:catalogText AS jsonb) -> i.plugin_code ->> i.description, i.description)
        ELSE i.description END';

    public function __construct(private ActivityPluginRegistry $plugins, private TranslationService $translations) {}

    public static function storedDescription(ActivityPluginInterface $plugin): string
    {
        return match ($plugin->code()) {
            'platform-typing' => 'Universal Monkeytype-grade touch typing trainer',
            'platform-cps' => '',
            default => self::canonicalDescription($plugin),
        };
    }

    private static function canonicalDescription(ActivityPluginInterface $plugin): string
    {
        return 'Canonical ' . $plugin->title() . ' activity';
    }

    /** @return array<string, array<string, string>> */
    public function descriptions(?string $locale): array
    {
        $messages = [];
        foreach ($this->plugins->codes() as $code) {
            $plugin = $this->plugins->get($code);
            if ($plugin instanceof QuizActivityPlugin) {
                continue; // Quizzes require an authored board and have no bootstrap entry.
            }
            $text = $this->translations->forAccount('activity.description.' . $code, $locale);
            $messages[$code][self::storedDescription($plugin)] = $text;
            // Earlier homework bootstrap entries used the canonical description for every plugin.
            $messages[$code][self::canonicalDescription($plugin)] = $text;
        }
        return $messages;
    }

    public function copyTitle(string $original, ?string $locale): string
    {
        $suffix = ' (' . $this->translations->forAccount('common.copy', $locale) . ')';
        return mb_substr($original, 0, 200 - mb_strlen($suffix)) . $suffix;
    }
}
