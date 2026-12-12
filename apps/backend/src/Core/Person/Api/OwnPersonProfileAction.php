<?php

declare(strict_types=1);

namespace App\Core\Person\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Person\Application\PersonRepository;
use App\Core\Person\Application\UpdatePerson;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class OwnPersonProfileAction
{
    public function __invoke(
        ServerRequestInterface $request,
        PersonRepository $persons,
        UpdatePerson $updatePerson,
        ResponseFactory $responses,
    ): ResponseInterface {
        $id = AuthenticatedIdentity::fromRequest($request)->personId;
        if ($id === null) {
            return $responses->notFound(ApiMessage::PERSON_ACTIVE_NOT_FOUND);
        }

        $person = $request->getMethod() === 'PATCH'
            ? $updatePerson->execute(PersonInput::updatePerson($id, $request->getParsedBody(), selfService: true))
            : $persons->findById($id);
        if ($person === null || $person->status !== 'active') {
            return $responses->notFound(ApiMessage::PERSON_ACTIVE_NOT_FOUND);
        }

        return $responses->success([
            'person' => $person->toArray(),
            'avatarBase64' => $persons->avatarBase64($id),
        ])->withHeader('Cache-Control', 'private, no-store');
    }
}
