<?php

declare(strict_types=1);

namespace App\Activity\Application\Mafia;

use App\Shared\Application\HttpError;
use DateTimeImmutable;
use DateTimeZone;

/**
 * One game under its row lock. Only the server deals roles, determines
 * eligible voters and evaluates ballots. A phase step survives concurrent votes.
 *
 * @psalm-import-type Settings from MafiaInput
 * @psalm-type Player = array{id:string,personId:?string,accountId:?string,name:?string,ready:bool,alive:bool,withdrawn:bool,role:?string}
 * @psalm-type Votes = array<int,array<string,array<string,?string>>>
 */
final class MafiaGame
{
    /**
     * @param Settings $settings
     * @param array<string,Player> $players
     * @param Votes $votes
     */
    public function __construct(
        public readonly string $id,
        public readonly string $organizationId,
        public readonly string $hostPersonId,
        public readonly string $hostAccountId,
        public readonly string $mode,
        public readonly string $title,
        public readonly string $createdAt,
        public array $settings,
        public string $phase,
        public int $step,
        public int $revision,
        public int $round,
        public ?DateTimeImmutable $deadline,
        public ?string $winner,
        public ?string $eliminatedId,
        public ?string $newGameId,
        public array $players,
        public array $votes,
        public readonly bool $live = true,
    ) {}

    public static function mafiaCount(int $players): int
    {
        return max(1, intdiv($players - 3, 4));
    }

    public function playerId(string $person, string $account): ?string
    {
        foreach ($this->players as $player) {
            if ($player['personId'] === $person && $player['accountId'] === $account && !$player['withdrawn']) {
                return $player['id'];
            }
        }
        return null;
    }

    /** @return list<string> */
    public function actions(bool $host, ?string $me): array
    {
        if ($this->phase === 'finished') {
            return $host && $this->newGameId === null ? ['rematch'] : [];
        }
        if ($this->phase === 'lobby') {
            if ($host) {
                return $this->readyToStart() ? ['start', 'finish'] : ['finish'];
            }
            if ($me !== null) {
                return ['ready', 'leave'];
            }
            return $this->mode === 'online' && count($this->players) < 25 ? ['join'] : [];
        }
        if ($host) {
            return $this->mode === 'table' && $this->voters() !== []
                ? ['advance', 'finish', 'vote'] : ['advance', 'finish'];
        }
        return $me !== null && isset($this->voters()[$me]) ? ['vote'] : [];
    }

    private function readyToStart(): bool
    {
        if (count($this->players) < ($this->mode === 'online' ? 6 : 4)) {
            return false;
        }
        foreach ($this->players as $player) {
            if (!$player['ready']) {
                return false;
            }
        }
        return true;
    }

    public function start(DateTimeImmutable $now): void
    {
        if ($this->phase !== 'lobby' || !$this->readyToStart()) {
            throw new HttpError(409, 'action_unavailable');
        }
        if ($this->mode === 'online') {
            $this->settings['mafiaCount'] = self::mafiaCount(count($this->players));
        }
        $roles = array_fill(0, $this->settings['mafiaCount'], 'mafia');
        if ($this->settings['doctor']) {
            $roles[] = 'doctor';
        }
        if ($this->settings['detective']) {
            $roles[] = 'detective';
        }
        while (count($roles) < count($this->players)) {
            $roles[] = 'citizen';
        }
        foreach (array_keys($this->players) as $id) {
            $index = random_int(0, count($roles) - 1);
            $this->players[$id]['role'] = $roles[$index];
            array_splice($roles, $index, 1);
        }
        $this->beginNight($now);
    }

    public function vote(string $voterId, ?string $targetId): void
    {
        if (!isset($this->voters()[$voterId])) {
            throw new HttpError(403, 'access_denied');
        }
        if ($targetId !== null) {
            $target = $this->players[$targetId] ?? null;
            if ($target === null || !$target['alive'] || $target['withdrawn']
                || ($this->phase !== 'doctor' && $targetId === $voterId)
                || ($this->phase === 'mafia' && $target['role'] === 'mafia')) {
                throw new HttpError(422, 'invalid_target');
            }
        }
        $this->votes[$this->round][$this->phase][$voterId] = $targetId;
    }

    /** @return array<string,Player> */
    private function voters(): array
    {
        if (!in_array($this->phase, ['mafia', 'doctor', 'detective', 'vote'], true)) {
            return [];
        }
        return array_filter($this->players, fn(array $p): bool =>
            $p['alive'] && !$p['withdrawn'] && ($this->phase === 'vote' || $p['role'] === $this->phase));
    }

    public function advance(DateTimeImmutable $now): void
    {
        switch ($this->phase) {
            case 'mafia':
            case 'doctor':
            case 'detective':
                $this->advanceNight($now);
                break;
            case 'dawn':
                $this->enter('discussion', $now);
                break;
            case 'discussion':
                $this->enter('vote', $now);
                break;
            case 'vote':
                $this->resolve('result', $this->selected('vote'), $now);
                break;
            case 'result':
                $this->beginNight($now);
                break;
            default:
                throw new HttpError(409, 'action_unavailable');
        }
    }

    private function beginNight(DateTimeImmutable $now): void
    {
        ++$this->round;
        $this->eliminatedId = null;
        $this->enter('mafia', $now);
    }

    private function advanceNight(DateTimeImmutable $now): void
    {
        foreach (['doctor', 'detective'] as $next) {
            if (($next === 'doctor' && $this->phase !== 'mafia') || $this->phase === 'detective') {
                continue;
            }
            foreach ($this->players as $player) {
                if ($player['alive'] && $player['role'] === $next) {
                    $this->enter($next, $now);
                    return;
                }
            }
        }
        $victim = $this->selected('mafia');
        $this->resolve('dawn', $victim === $this->selected('doctor') ? null : $victim, $now);
    }

    /** A tie, an abstention winning the vote or an empty ballot eliminates nobody. */
    private function selected(string $phase): ?string
    {
        $counts = [];
        foreach ($this->votes[$this->round][$phase] ?? [] as $voter => $target) {
            if (!$this->players[$voter]['alive'] || ($target !== null && !$this->players[$target]['alive'])) {
                continue;
            }
            $key = $target ?? '';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        if ($counts === []) {
            return null;
        }
        $leaders = array_keys($counts, max($counts), true);
        return count($leaders) === 1 && $leaders[0] !== '' ? $leaders[0] : null;
    }

    private function resolve(string $phase, ?string $victim, DateTimeImmutable $now): void
    {
        $this->eliminatedId = $victim;
        if ($victim !== null) {
            $this->players[$victim]['alive'] = false;
        }
        if (!$this->checkWinner()) {
            $this->enter($phase, $now);
        }
    }

    private function checkWinner(): bool
    {
        $mafia = $others = 0;
        foreach ($this->players as $player) {
            if ($player['alive']) {
                if ($player['role'] === 'mafia') {
                    ++$mafia;
                } else {
                    ++$others;
                }
            }
        }
        if ($mafia === 0 || $mafia >= $others) {
            $this->finish($mafia === 0 ? ($others === 0 ? 'cancelled' : 'citizens') : 'mafia');
            return true;
        }
        return false;
    }

    private function enter(string $phase, DateTimeImmutable $now): void
    {
        $this->phase = $phase;
        ++$this->step;
        if ($this->mode === 'online') {
            $duration = match ($phase) {
                'discussion' => $this->settings['discussionSeconds'],
                'vote' => $this->settings['voteSeconds'],
                'dawn', 'result' => 8,
                default => $this->settings['nightSeconds'],
            };
            $this->deadline = $now->modify("+{$duration} seconds");
        }
    }

    public function finish(string $winner = 'cancelled'): void
    {
        $this->phase = 'finished';
        ++$this->step;
        $this->deadline = null;
        $this->winner = $winner;
    }

    /**
     * A departed member cannot cast a vote or retain a seat. Keep the private
     * record for history, and omit it from the room and future ballots.
     * @param array<string,string> $names
     */
    public function reconcile(array $names, DateTimeImmutable $now): void
    {
        if ($this->phase === 'finished') {
            return;
        }
        if (!isset($names[$this->hostPersonId])) {
            $this->finish();
            return;
        }
        $changed = false;
        foreach ($this->players as $id => $player) {
            if ($player['personId'] === null || $player['withdrawn'] || isset($names[$player['personId']])) {
                continue;
            }
            if ($this->phase === 'lobby') {
                unset($this->players[$id]);
            } else {
                $this->players[$id]['withdrawn'] = true;
                $this->players[$id]['alive'] = false;
            }
            $changed = true;
        }
        if (!$changed || $this->phase === 'lobby' || $this->checkWinner()) {
            return;
        }
        if (in_array($this->phase, ['doctor', 'detective'], true) && $this->voters() === []) {
            $this->advance($now);
        }
    }

    /**
     * @param array<string,string> $names
     * @return array<string,mixed>
     */
    public function snapshot(bool $host, ?string $me, array $names, DateTimeImmutable $now): array
    {
        $players = [];
        $myRole = $me !== null ? $this->players[$me]['role'] : null;
        $reveal = $host || in_array($this->winner, ['mafia', 'citizens'], true);
        foreach ($this->players as $id => $player) {
            $person = $player['personId'];
            if ($player['withdrawn'] || ($person !== null && !isset($names[$person]))) {
                continue;
            }
            $visible = $reveal || $id === $me || !$player['alive']
                || ($myRole === 'mafia' && $player['role'] === 'mafia');
            $players[] = [
                'id' => $id,
                'name' => $person !== null ? $names[$person] : $player['name'],
                'alive' => $player['alive'],
                'ready' => $player['ready'],
                'role' => $visible ? $player['role'] : null,
            ];
        }
        $visibleSeats = array_fill_keys(array_column($players, 'id'), true);
        $votes = [];
        foreach ($this->votes[$this->round][$this->phase] ?? [] as $voter => $target) {
            if (($host || $voter === $me) && isset($visibleSeats[$voter])
                && ($target === null || isset($visibleSeats[$target]))) {
                $votes[] = ['voterId' => $voter, 'targetId' => $target];
            }
        }
        $checks = [];
        if ($host || $myRole === 'detective') {
            foreach ($this->votes as $round => $phases) {
                if ($round === $this->round && $this->phase === 'detective') {
                    continue;
                }
                foreach ($phases['detective'] ?? [] as $voter => $target) {
                    if ($target !== null && isset($visibleSeats[$target], $visibleSeats[$voter])) {
                        $checks[] = ['round' => $round, 'playerId' => $target, 'mafia' => $this->players[$target]['role'] === 'mafia'];
                    }
                }
            }
        }
        $settings = $this->settings;
        if ($this->phase === 'lobby' && $this->mode === 'online') {
            $settings['mafiaCount'] = self::mafiaCount(count($players));
        }
        return [
            'id' => $this->id, 'title' => $this->title, 'mode' => $this->mode,
            'phase' => $this->phase, 'round' => $this->round, 'playerCount' => count($players),
            'isHost' => $host, 'joined' => $me !== null, 'createdAt' => $this->createdAt,
            'winner' => $this->winner, 'step' => $this->step, 'revision' => $this->revision,
            'live' => $this->live,
            'serverTime' => self::iso($now), 'deadline' => $this->deadline === null ? null : self::iso($this->deadline),
            'hostName' => $names[$this->hostPersonId] ?? '', 'settings' => $settings,
            'players' => $players, 'me' => $me, 'votes' => $votes, 'checks' => $checks,
            'eliminatedId' => $this->eliminatedId !== null && isset($visibleSeats[$this->eliminatedId]) ? $this->eliminatedId : null,
            'actions' => $this->actions($host, $me),
            'newGameId' => $this->newGameId,
        ];
    }

    public static function iso(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
