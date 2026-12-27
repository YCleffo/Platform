<?php

declare(strict_types=1);

namespace App\Core\Settings\Api;

use App\Api\Shared\OrganizationInput;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Settings\Application\FeatureFlagCodes;
use App\Core\Settings\Application\OptionalFeatureAccess;
use App\PlatformRuntime\InstallationAccess;
use App\Shared\Application\HttpError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class OwnCapabilitiesAction
{
    public function __invoke(
        ServerRequestInterface $request,
        ModuleRepository $modules,
        \App\Core\Organization\Application\OrganizationContext $organizations,
        InstallationAccess $installation,
        OptionalFeatureAccess $features,
        ResponseFactory $responses,
    ): ResponseInterface {
        $identity = AuthenticatedIdentity::fromRequest($request);
        $account = $identity->accountId;
        try {
            $org = OrganizationInput::Request->resolve($request, false);
            if ($org !== '') {
                if (!\App\Api\Shared\Uuid::isValid($org)) {
                    return $responses->forStatus(400);
                }
                try {
                    $organizations->resolve($identity, $org);
                } catch (\DomainException) {
                    return $responses->forStatus(403);
                }
            }
            $enabled = [];
            foreach ($modules->findAll() as $module) {
                $enabled[$module->code] = $module->enabled;
            }
            $calls = ($enabled['chat'] ?? false) && $features->allows(FeatureFlagCodes::CALLS, $org, $account);
            return $responses->success([
                'modules' => (object) $enabled,
                'limits' => (object) $installation->limits(),
                'features' => [
                    FeatureFlagCodes::AUDIO => $calls && $features->allows(FeatureFlagCodes::AUDIO, $org, $account),
                    FeatureFlagCodes::VIDEO => $calls && $features->allows(FeatureFlagCodes::VIDEO, $org, $account),
                    'activity.platform-typing' => ($enabled['activity'] ?? false)
                        && $features->allows('activity.platform-typing', $org, $account),
                ],
            ])->withHeader('Cache-Control', 'private, no-store');
        } catch (HttpError $error) {
            return $responses->forStatus($error->status);
        }
    }
}
