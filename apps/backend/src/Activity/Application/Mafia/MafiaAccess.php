<?php

declare(strict_types=1);

namespace App\Activity\Application\Mafia;

use App\Activity\Application\ActivityAccess;
use App\Activity\Infrastructure\PostgresMafiaStore;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use App\Core\Rbac\Application\PermissionService;
use App\Shared\Application\HttpError;

/** @psalm-type Actor = array{person:string,account:string,canCreate:bool,online:bool} */
final readonly class MafiaAccess
{
    public const CODE = 'platform-mafia';
    private const ONLINE = ['activity.use', 'realtime.connect'];
    private const HOST = ['activity.use', 'activity.create'];

    public function __construct(
        private ActivityAccess $activity,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private PostgresMafiaStore $store,
        private PrivacyResourceUsePolicy $privacy,
    ) {}

    /** @return Actor */
    public function actor(AuthenticatedIdentity $identity, string $org): array
    {
        $person = $this->activity->assertAccess($identity, $org, 'activity.use');
        if (!$this->privacy->allowed($person, MafiaPrivacy::RESOURCE, $person, 'activity')) {
            throw new HttpError(403, 'access_denied');
        }
        $this->activity->availability->assertEnabled($org, self::CODE, $identity->accountId);
        return [
            'person' => $person,
            'account' => $identity->accountId,
            'canCreate' => $this->permissions->hasPermission($identity->accountId, 'activity.create'),
            'online' => $this->permissions->hasPermission($identity->accountId, 'realtime.connect'),
        ];
    }

    public function lockPlugin(string $org): string
    {
        $this->activity->availability->lockEnabled($org, self::CODE);
        return $this->generation($org);
    }

    public function generation(string $org): string
    {
        return $this->activity->availability->generation($org, self::CODE);
    }

    public function canSubscribe(string $account, string $person, string $org, string $game): bool
    {
        try {
            $actor = $this->actor(new AuthenticatedIdentity($account, $person, '', [], [], null, null), $org);
        } catch (HttpError $e) {
            if ($e->status === 403 || $e->status === 404) {
                return false;
            }
            throw $e;
        }
        return $actor['online'] && $this->store->subscribed($org, $game, $this->generation($org), $person, $account, $actor['canCreate']);
    }

    /**
     * Read current public names and roles in batches. A different account
     * belonging to the same person cannot inherit the original seat.
     * @return array<string,string>
     */
    public function names(MafiaGame $game): array
    {
        $hosts = $this->hosts($game->organizationId, $game->mode === 'online', [$game->hostPersonId]);
        $host = $hosts[$game->hostPersonId] ?? null;
        $names = $host !== null && in_array($game->hostAccountId, $host['accountIds'], true)
            ? [$game->hostPersonId => $host['name']] : [];
        if ($game->mode === 'table') {
            return $names;
        }
        $ids = [];
        foreach ($game->players as $player) {
            if ($player['personId'] !== null && !$player['withdrawn']) {
                $ids[] = $player['personId'];
            }
        }
        $allowed = $this->privacy->allowedResources(array_combine($ids, $ids), MafiaPrivacy::RESOURCE, 'activity');
        $grants = $this->organizations->grantedMembers($game->organizationId, self::ONLINE, array_values($allowed));
        foreach ($game->players as $player) {
            $person = $player['personId'];
            if ($person !== null && isset($grants[$person]) && in_array($player['accountId'], $grants[$person]['accountIds'], true)) {
                $names[$person] = $grants[$person]['name'];
            }
        }
        return $names;
    }

    /**
     * @param list<string> $people
     * @return array<string,array{name:string,role:string,accountIds:list<string>}>
     */
    public function hosts(string $org, bool $online, array $people): array
    {
        $allowed = $this->privacy->allowedResources(array_combine($people, $people), MafiaPrivacy::RESOURCE, 'activity');
        return $this->organizations->grantedMembers(
            $org,
            $online ? [...self::HOST, 'realtime.connect'] : self::HOST,
            array_values($allowed),
        );
    }
}
