<?php

declare(strict_types=1);

namespace App\Activity\Application\Mafia;

use App\Api\Shared\Uuid;
use App\Core\Shared\Domain\ValueNormalizer;
use App\Shared\Application\HttpError;
use InvalidArgumentException;

/**
 * Validate and normalize before hashing so key order and omitted defaults do
 * not change the identity of a retried command.
 *
 * @psalm-type Settings = array{mafiaCount:int,doctor:bool,detective:bool,nightSeconds:int,discussionSeconds:int,voteSeconds:int}
 * @psalm-type Creation = array{commandId:string,mode:string,title:string,names:list<string>,settings:Settings}
 * @psalm-type Command = array{commandId:string,step:int,type:string,ready:?bool,voterId:?string,targetId:?string}
 */
final class MafiaInput
{
    /**
     * @param array<string,mixed> $input
     * @return Creation
     */
    public static function creation(array $input): array
    {
        $mode = $input['mode'] ?? null;
        if ($mode !== 'online' && $mode !== 'table') {
            throw new HttpError(422, 'invalid_input');
        }
        $table = $mode === 'table';
        self::only($input, $table
            ? ['commandId', 'mode', 'title', 'names', 'doctor', 'detective', 'mafiaCount']
            : ['commandId', 'mode', 'title', 'nightSeconds', 'discussionSeconds', 'voteSeconds']);
        $names = [];
        if ($table) {
            $raw = $input['names'] ?? null;
            if (!is_array($raw) || !array_is_list($raw) || count($raw) < 4 || count($raw) > 25) {
                throw new HttpError(422, 'invalid_input');
            }
            $seen = [];
            foreach ($raw as $value) {
                $name = self::text($value, 60);
                $key = mb_strtolower($name, 'UTF-8');
                if (isset($seen[$key])) {
                    throw new HttpError(422, 'invalid_input');
                }
                $seen[$key] = true;
                $names[] = $name;
            }
        }
        $doctor = self::flag($input, 'doctor');
        $detective = self::flag($input, 'detective');
        $mafia = self::number($input, 'mafiaCount', MafiaGame::mafiaCount(count($names)), 1, 12);
        if ($table && ($mafia * 2 >= count($names) || $mafia + (int) $doctor + (int) $detective >= count($names))) {
            throw new HttpError(422, 'invalid_input');
        }
        return [
            'commandId' => self::uuid($input['commandId'] ?? null),
            'title' => self::text($input['title'] ?? null, 120),
            'mode' => $mode,
            'names' => $names,
            'settings' => [
                'mafiaCount' => $mafia, 'doctor' => $doctor, 'detective' => $detective,
                'nightSeconds' => self::number($input, 'nightSeconds', 45, 10, 120),
                'discussionSeconds' => self::number($input, 'discussionSeconds', 90, 15, 300),
                'voteSeconds' => self::number($input, 'voteSeconds', 45, 10, 120),
            ],
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return Command
     */
    public static function command(array $input): array
    {
        $type = $input['type'] ?? null;
        $step = $input['step'] ?? null;
        if (!is_string($type) || !is_int($step) || $step < 0 || $step > 2147483647) {
            throw new HttpError(422, 'invalid_input');
        }
        $extra = match ($type) {
            'join', 'leave', 'start', 'advance', 'finish', 'rematch' => [],
            'ready' => ['ready'],
            'vote' => ['voterId', 'targetId'],
            default => throw new HttpError(422, 'invalid_input'),
        };
        self::only($input, ['commandId', 'step', 'type', ...$extra]);
        $ready = $input['ready'] ?? null;
        if (($type === 'ready' && !is_bool($ready)) || ($type === 'vote' && !array_key_exists('targetId', $input))) {
            throw new HttpError(422, 'invalid_input');
        }
        return [
            'commandId' => self::uuid($input['commandId'] ?? null),
            'step' => $step,
            'type' => $type,
            'ready' => is_bool($ready) ? $ready : null,
            'voterId' => array_key_exists('voterId', $input) ? self::uuid($input['voterId']) : null,
            'targetId' => isset($input['targetId']) ? self::uuid($input['targetId']) : null,
        ];
    }

    public static function uuid(mixed $value): string
    {
        if (!is_string($value) || !Uuid::isValid($value)) {
            throw new HttpError(422, 'invalid_uuid');
        }
        return strtolower($value);
    }

    private static function text(mixed $value, int $length): string
    {
        if (!is_string($value)) {
            throw new HttpError(422, 'invalid_input');
        }
        try {
            return ValueNormalizer::normalizeDisplayName($value, $length) ?? throw new HttpError(422, 'invalid_input');
        } catch (InvalidArgumentException) {
            throw new HttpError(422, 'invalid_input');
        }
    }

    /**
     * @param array<string,mixed> $input
     * @param list<string> $keys
     */
    private static function only(array $input, array $keys): void
    {
        if (array_diff(array_keys($input), $keys) !== []) {
            throw new HttpError(422, 'invalid_input');
        }
    }

    /** @param array<string,mixed> $input */
    private static function flag(array $input, string $key): bool
    {
        $value = array_key_exists($key, $input) ? $input[$key] : true;
        if (!is_bool($value)) {
            throw new HttpError(422, 'invalid_input');
        }
        return $value;
    }

    /** @param array<string,mixed> $input */
    private static function number(array $input, string $key, int $default, int $min, int $max): int
    {
        $value = array_key_exists($key, $input) ? $input[$key] : $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new HttpError(422, 'invalid_input');
        }
        return $value;
    }
}
