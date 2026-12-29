<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Core\Internationalization\Application\TranslationService;

/** Present search results and Trash snapshots without changing the saved metadata or file paths. */
final readonly class WorkspaceItemLabels
{
    public function __construct(private TranslationService $translations) {}

    public function activity(string $plugin, string $status, ?string $locale): string
    {
        return $this->translations->forAccount('activity.plugin.' . $plugin, $locale)
            . ' · ' . $this->translations->forAccount('workspace.item.status.' . $status, $locale);
    }

    public function media(string $kind, string $mime, ?string $locale): string
    {
        return $this->translations->forAccount('media.kind.' . $kind, $locale) . ' · ' . $mime;
    }

    /** @param array<string, mixed> $item */
    public function trashSubtitle(array $item, ?string $locale): string
    {
        $meta = $item['metadata'] ?? null;
        if (!is_array($meta)) {
            $meta = [];
        }
        $plugin = $meta['pluginCode'] ?? null;
        $kind = $meta['kind'] ?? null;
        $mime = $meta['mime'] ?? null;
        $type = $meta['type'] ?? null;
        $status = $meta['status'] ?? null;
        return match ($item['entityType']) {
            'activity.definition' => is_string($plugin) && is_string($status)
                ? $this->activity($plugin, $status, $locale) : '',
            'media.asset' => is_string($kind) && is_string($mime)
                ? $this->media($kind, $mime, $locale) : '',
            'education.homework' => is_string($type) && is_string($status)
                ? $this->translations->forAccount('education.search.homework', $locale)
                    . ' · ' . $this->translations->forAccount('education.homework.type.' . $type, $locale)
                    . ' (' . $this->translations->forAccount('workspace.item.status.' . $status, $locale) . ')'
                : $this->translations->forAccount('education.search.homework', $locale),
            default => (string) ($item['subtitle'] ?? ''),
        };
    }
}
