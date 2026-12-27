<?php

declare(strict_types=1);

namespace App\Notifications\Application;

/** Shared content and delivery constraints for one or many recipients. */
final readonly class NotificationRequest
{
    public string $category;
    public string $title;
    public string $priority;
    public string $groupKey;

    /** @param array<string, mixed> $payload */
    public function __construct(
        string $category,
        public string $kind,
        string $title,
        public string $body = '',
        public ?string $roomId = null,
        public ?string $messageId = null,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public ?string $resourcePath = null,
        public ?string $parentStudentId = null,
        public ?string $eventKey = null,
        string $priority = 'normal',
        public array $payload = [],
        public ?string $accountId = null,
        ?string $groupKey = null,
    ) {
        $this->category = NotificationTypeRegistry::categoryFor($kind, $category);
        $this->title = mb_substr($title, 0, 255);
        $this->priority = in_array($priority, ['low', 'normal', 'high', 'urgent'], true)
            ? $priority
            : NotificationTypeRegistry::defaultPriority($kind);
        $this->groupKey = $groupKey !== null && $groupKey !== '' ? mb_substr($groupKey, 0, 160) : $this->category;
    }
}
