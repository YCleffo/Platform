<?php

declare(strict_types=1);

use App\Core\Auth\Application\AccountSecurityNotifier;
use App\Core\Communication\Application\EmailService;
use App\Core\Communication\Application\ProductNotificationEmailGuard;
use App\Core\Notification\Application\SecurityNotificationPort;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Chat\Application\ChatAccess;
use App\Chat\Application\ChatAfterCommit;
use App\Chat\Application\ChatContextPolicyInterface;
use App\Chat\Application\ChatDiscoveryService;
use App\Chat\Application\ChatMessageComposer;
use App\Chat\Application\ChatMessageQueryService;
use App\Chat\Application\ChatMessageService;
use App\Chat\Application\ChatRoomService;
use App\Chat\Application\ChatService;
use App\Chat\Infrastructure\ChatMediaAccessAuthorizer;
use App\Chat\Infrastructure\DefaultChatContextPolicy;
use App\Education\Application\EducationAccess;
use App\Education\Infrastructure\EducationChatContextPolicy;
use App\Education\Infrastructure\EducationMediaAccessAuthorizer;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Infrastructure\NotificationMediaAdapter;
use App\Notifications\Application\NotificationsService;
use App\Notifications\Application\BillingNotificationFeedClient;
use App\Notifications\Application\BillingNotificationRecipientPolicy;
use App\Notifications\Application\NotificationEmailGuard;
use App\Notifications\Infrastructure\HttpBillingNotificationFeedClient;
use App\Notifications\Application\SecurityNotificationAdapter;
use App\Notifications\Application\WebPushDelivery;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Realtime\Application\RealtimeService;
use App\Realtime\Infrastructure\DefaultRealtimeChannelAuthorizer;
use App\Realtime\Infrastructure\WebSocketServer;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/** @var array<string, mixed> $params */
$redis = $params['redis'] ?? [];

return [
    BillingNotificationFeedClient::class => HttpBillingNotificationFeedClient::class,
    BillingNotificationRecipientPolicy::class => [
        '__construct()' => [
            'controlPlaneUrl' => $params['runtimeControlPlaneUrl'] ?? '',
            'credentialReference' => $params['runtimeDeploymentCredentialReference'] ?? '',
        ],
    ],
    ProductNotificationEmailGuard::class => NotificationEmailGuard::class,
    ChatAccess::class => ChatAccess::class,
    ChatAfterCommit::class => ChatAfterCommit::class,
    ChatMessageService::class => ChatMessageService::class,
    ChatMessageComposer::class => ChatMessageComposer::class,
    ChatMessageQueryService::class => ChatMessageQueryService::class,
    ChatRoomService::class => ChatRoomService::class,
    ChatDiscoveryService::class => ChatDiscoveryService::class,
    ChatService::class => ChatService::class,
    AccountSecurityNotifier::class => [
        '__construct()' => [
            'inbox' => \Yiisoft\Definitions\Reference::to(SecurityNotificationPort::class),
            'organizations' => \Yiisoft\Definitions\Reference::to(OrganizationRepository::class),
        ],
    ],
    WebPushDelivery::class => [
        '__construct()' => ['notifications' => \Yiisoft\Definitions\Reference::to(NotificationsService::class),
            'billing' => \Yiisoft\Definitions\Reference::to(BillingNotificationRecipientPolicy::class)],
    ],
    SecurityNotificationPort::class => SecurityNotificationAdapter::class,
    NotificationsService::class => static function (ContainerInterface $container): NotificationsService {
        $education = getenv('EDUCATION_ENABLED') === '1' && class_exists(EducationAccess::class)
            ? static fn(): EducationAccess => $container->get(EducationAccess::class)
            : null;
        return new NotificationsService(
            $container->get(ConnectionInterface::class),
            $container->get(OrganizationRepository::class),
            $container->get(PermissionService::class),
            $container->get(RealtimeService::class),
            $education,
            $container->get(EmailService::class),
            $container->get(BillingNotificationRecipientPolicy::class),
            class_exists(NotificationMediaAdapter::class) ? $container->get(NotificationMediaAdapter::class) : null,
        );
    },
    RealtimeChannelAuthorizerInterface::class => DefaultRealtimeChannelAuthorizer::class,
    WebSocketServer::class => [
        '__construct()' => [
            'redisHost' => (string) ($redis['host'] ?? '127.0.0.1'),
            'redisPort' => (int) ($redis['port'] ?? 6379),
            'redisDatabase' => (int) ($redis['database'] ?? 0),
            'redisPassword' => (string) ($redis['password'] ?? ''),
            'allowedOrigins' => (string) (getenv('REALTIME_ALLOWED_ORIGINS') ?: ''),
        ],
    ],
    RealtimeService::class => [
        '__construct()' => [
            'ticketSecret' => (string) ($params['auth']['totpEncryptionKey'] ?? ''),
        ],
    ],
    ChatContextPolicyInterface::class => getenv('EDUCATION_ENABLED') === '1' && class_exists(EducationChatContextPolicy::class)
        ? ['class' => EducationChatContextPolicy::class]
        : ['class' => DefaultChatContextPolicy::class],
    MediaAccessAuthorizer::class => static function (
        ConnectionInterface $db,
    ): MediaAccessAuthorizer {
        $education = getenv('EDUCATION_ENABLED') === '1' && class_exists(EducationMediaAccessAuthorizer::class)
            ? new EducationMediaAccessAuthorizer($db)
            : null;
        return new ChatMediaAccessAuthorizer($db, $education);
    },
];
