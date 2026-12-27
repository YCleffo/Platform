<?php

declare(strict_types=1);

use App\Activity\Application\ActivityAccess;
use App\Activity\Application\Mafia\MafiaAccess;
use App\Core\Account\Application\GetAccount;
use App\Core\Auth\Application\AccountSecurityNotifier;
use App\Core\Auth\Application\AuthenticationService;
use App\Core\Communication\Application\ProductNotificationEmailGuard;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Notification\Application\SecurityNotificationPort;
use App\Core\Organization\Application\OrganizationAccessPolicy;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Presence\Application\PresenceVisibilityPolicy;
use App\Core\Rbac\Application\PermissionService;
use App\Chat\Application\Calls\CallService;
use App\Chat\Application\ChatAccess;
use App\Chat\Application\ChatAfterCommit;
use App\Chat\Application\ChatContextPolicyInterface;
use App\Chat\Application\ChatDiscoveryService;
use App\Chat\Application\ChatMessageComposer;
use App\Chat\Application\ChatMessagePrivacy;
use App\Chat\Application\ChatMessageQueryService;
use App\Chat\Application\ChatMessageService;
use App\Chat\Application\ChatRoomService;
use App\Chat\Application\ChatRoomVisibility;
use App\Chat\Application\ChatService;
use App\Chat\Application\DefaultChatContextPolicy;
use App\Chat\Infrastructure\ChatMediaAccessAuthorizer;
use App\Chat\Infrastructure\LiveKitMediaProvider;
use App\DeviceManagement\Application\DeviceAccess;
use App\Education\Application\EducationAccess;
use App\Education\Infrastructure\EducationChatContextPolicy;
use App\Education\Infrastructure\EducationMediaAccessAuthorizer;
use App\Education\Infrastructure\NotificationEducationAdapter;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Application\MediaService;
use App\Media\Infrastructure\ChatMediaAdapter;
use App\Media\Infrastructure\MediaAssetPurger;
use App\Media\Infrastructure\MediaErasureHandler;
use App\Media\Infrastructure\MediaRetention;
use App\Storage\Application\StorageCleanup;
use App\Media\Infrastructure\NotificationMediaAdapter;
use App\Notifications\Application\NotificationAccess;
use App\Notifications\Application\NotificationsAvailability;
use App\Notifications\Application\NotificationsService;
use App\Notifications\Application\BillingNotificationFeedClient;
use App\Notifications\Application\BillingNotificationRecipientPolicy;
use App\Notifications\Application\NotificationEmailGuard;
use App\Notifications\Application\NotificationEmailDelivery;
use App\Notifications\Infrastructure\HttpBillingNotificationFeedClient;
use App\Notifications\Application\SecurityNotificationAdapter;
use App\Notifications\Application\WebPushDelivery;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Realtime\Application\RealtimeService;
use App\Realtime\Infrastructure\DefaultRealtimeChannelAuthorizer;
use App\Realtime\Infrastructure\PresenceSettingObserver;
use App\Realtime\Infrastructure\WebSocketServer;
use App\Storage\Application\StorageAccess;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/** @var array<string, mixed> $params */
$redis = $params['redis'] ?? [];
$educationEnabled = getenv('EDUCATION_ENABLED') === '1' && class_exists(EducationAccess::class);
$deviceAccess = static fn(ContainerInterface $container): ?Closure => $educationEnabled && class_exists(DeviceAccess::class)
    ? static fn(): DeviceAccess => $container->get(DeviceAccess::class) : null;
$storageAccess = static fn(ContainerInterface $container): ?Closure => $educationEnabled && class_exists(StorageAccess::class)
    ? static fn(): StorageAccess => $container->get(StorageAccess::class) : null;

return [
    BillingNotificationFeedClient::class => HttpBillingNotificationFeedClient::class,
    BillingNotificationRecipientPolicy::class => [
        '__construct()' => [
            'controlPlaneUrl' => $params['runtimeControlPlaneUrl'] ?? '',
            'credentialReference' => $params['runtimeDeploymentCredentialReference'] ?? '',
        ],
    ],
    ProductNotificationEmailGuard::class => NotificationEmailGuard::class,
    ChatMediaAdapter::class => static fn(ContainerInterface $container): ChatMediaAdapter => new ChatMediaAdapter(
        $container->get(ConnectionInterface::class),
        $container->get(MediaService::class),
        static fn(): MediaAccessAuthorizer => $container->get(MediaAccessAuthorizer::class),
    ),
    ChatAccess::class => [
        '__construct()' => ['media' => class_exists(ChatMediaAdapter::class)
            ? \Yiisoft\Definitions\Reference::to(ChatMediaAdapter::class) : null],
    ],
    CallService::class => [
        '__construct()' => [
            'media' => match (getenv('CALLS_MEDIA_PROVIDER')) {
                false, '', 'disabled' => null,
                'livekit' => new LiveKitMediaProvider(
                    new \GuzzleHttp\Client(),
                    getenv('LIVEKIT_INTERNAL_URL') ?: 'http://livekit:7880',
                    getenv('LIVEKIT_API_KEY') ?: '',
                    getenv('LIVEKIT_API_SECRET') ?: '',
                ),
                default => throw new \RuntimeException('Unknown calls media provider.'),
            },
        ],
    ],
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
    WebPushDelivery::class => WebPushDelivery::class,
    SecurityNotificationPort::class => SecurityNotificationAdapter::class,
    NotificationsService::class => [
        '__construct()' => ['email' => \Yiisoft\Definitions\Reference::to(NotificationEmailDelivery::class)],
    ],
    NotificationAccess::class => static function (ContainerInterface $container) use ($educationEnabled, $deviceAccess, $storageAccess): NotificationAccess {
        $education = $educationEnabled
            ? static fn(): EducationAccess => $container->get(EducationAccess::class)
            : null;
        return new NotificationAccess(
            $container->get(ConnectionInterface::class),
            $container->get(OrganizationRepository::class),
            $container->get(OrganizationAccessPolicy::class),
            $container->get(PermissionService::class),
            $container->get(NotificationsAvailability::class),
            $container->get(GetAccount::class),
            $education,
            $container->get(BillingNotificationRecipientPolicy::class),
            class_exists(NotificationMediaAdapter::class) ? $container->get(NotificationMediaAdapter::class) : null,
            $container->get(ChatRoomVisibility::class),
            $container->get(ActivityAccess::class),
            $deviceAccess($container),
            $storageAccess($container),
            $educationEnabled && class_exists(NotificationEducationAdapter::class)
                ? static fn(): NotificationEducationAdapter => $container->get(NotificationEducationAdapter::class) : null,
        );
    },
    RealtimeChannelAuthorizerInterface::class => static function (ContainerInterface $container) use ($deviceAccess, $storageAccess): DefaultRealtimeChannelAuthorizer {
        return new DefaultRealtimeChannelAuthorizer(
            $container->get(ChatRoomVisibility::class),
            $container->get(OrganizationRepository::class),
            $container->get(PermissionService::class),
            $container->get(ActivityAccess::class),
            $container->get(AuthenticationService::class),
            $container->get(ModuleRepository::class),
            $container->get(PresenceVisibilityPolicy::class),
            $deviceAccess($container),
            $storageAccess($container),
            class_exists(MafiaAccess::class)
                ? static fn(): MafiaAccess => $container->get(MafiaAccess::class) : null,
        );
    },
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
    PresenceSettingObserver::class => static fn(ContainerInterface $container): PresenceSettingObserver =>
        new PresenceSettingObserver(
            $container->get(GetAccount::class),
            $container->get(OrganizationRepository::class),
            static fn(): RealtimeService => $container->get(RealtimeService::class),
        ),
    EducationChatContextPolicy::class => static fn(ContainerInterface $container): EducationChatContextPolicy =>
        new EducationChatContextPolicy(
            $container->get(ConnectionInterface::class),
            $container->get(OrganizationRepository::class),
            $container->get(DefaultChatContextPolicy::class),
            $container->get(ModuleRepository::class),
            $container->get(PermissionService::class),
            static fn(): EducationAccess => $container->get(EducationAccess::class),
        ),
    ChatContextPolicyInterface::class => getenv('EDUCATION_ENABLED') === '1' && class_exists(EducationChatContextPolicy::class)
        ? \Yiisoft\Definitions\Reference::to(EducationChatContextPolicy::class)
        : \Yiisoft\Definitions\Reference::to(DefaultChatContextPolicy::class),
    MediaErasureHandler::class => static function (
        ConnectionInterface $db,
        MediaRetention $inventory,
        MediaAssetPurger $purger,
        StorageCleanup $cleanup,
        ContainerInterface $container,
    ): MediaErasureHandler {
        $chat = class_exists(ChatMessagePrivacy::class) ? $container->get(ChatMessagePrivacy::class) : null;
        return new MediaErasureHandler($db, $inventory, $purger, $cleanup, $chat === null ? null : $chat->detachAsset(...));
    },
    MediaAccessAuthorizer::class => static function (
        ConnectionInterface $db,
        ChatRoomVisibility $visibility,
        ContainerInterface $container,
    ): MediaAccessAuthorizer {
        $education = getenv('EDUCATION_ENABLED') === '1' && class_exists(EducationMediaAccessAuthorizer::class)
            ? $container->get(EducationMediaAccessAuthorizer::class)
            : null;
        return new ChatMediaAccessAuthorizer($db, $visibility, $education);
    },
];
