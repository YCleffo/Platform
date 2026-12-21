<?php

declare(strict_types=1);

namespace App\DeviceManagement\Application;

/** Project agent diagnostics for operators without exposing raw student data or file paths. */
final class DeviceDiagnostics
{
    /**
     * @param array<string,mixed> $event
     * @return array<string,mixed>
     */
    public static function event(array $event): array
    {
        $kind = $event['kind'];
        if (!in_array($kind, ['session_state', 'assignment_cancelled', 'recovery_requested',
            'local_end_requested', 'agent_error', 'session_error', 'boot'], true)) {
            $event['kind'] = 'agent_event';
        }
        $payload = $event['payload'];
        $visible = [];
        if ($kind === 'session_state' && is_array($payload)) {
            foreach (['from', 'status'] as $field) {
                $value = $payload[$field] ?? null;
                if (is_string($value) && isset(SessionTransitions::ALLOWED[$value])) {
                    $visible[$field] = $value;
                }
            }
        }
        $event['payload'] = $visible === [] ? (object) [] : $visible;
        return $event;
    }

    /**
     * @param array<string,mixed> $command
     * @return array<string,mixed>
     */
    public static function command(array $command): array
    {
        // The agent still receives the full start_session command on its authenticated channel.
        $payload = $command['payload'];
        $command['payload'] = is_array($payload) && is_string($payload['sessionId'] ?? null)
            ? ['sessionId' => $payload['sessionId']] : (object) [];
        return $command;
    }

    public static function version(mixed $value): ?string
    {
        return is_string($value) && preg_match('~^(?:platform-agent/)?[0-9]{1,6}(?:\.[0-9]{1,6}){1,3}$~D', $value) === 1
            ? $value : null;
    }

    /** @return ?array{stage:string,completed:int,total:int} */
    public static function progress(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $stage = $value['stage'] ?? null;
        $completed = $value['completed'] ?? null;
        $total = $value['total'] ?? null;
        if (!is_string($stage) || !in_array($stage, ['awaiting_windows_logon', 'active', 'sync_in', 'sync_out',
            'syncing_in', 'syncing_out', 'preparing', 'cleanup'], true)
            || !is_int($completed) || !is_int($total) || $completed < 0 || $total < $completed) {
            return null;
        }
        return ['stage' => $stage, 'completed' => $completed, 'total' => $total];
    }

    /** @return ?array{code:string,message:string,at:string} */
    public static function error(mixed $value): ?array
    {
        $at = is_array($value) ? ($value['at'] ?? null) : null;
        if (!is_array($value) || !is_string($at)) {
            return null;
        }
        $code = $value['code'] ?? $value['message'] ?? null;
        if (is_string($code) && preg_match('/^platform_rejected:([45][0-9]{2})(?::|$)/D', $code, $status) === 1) {
            $code = 'platform_rejected:' . $status[1];
        } elseif (!is_string($code) || !in_array($code, ['network_error', 'integrity_error', 'version_conflict', 'local_io_error',
            'local_access_error', 'agent_error', 'session_error'], true)) {
            $code = 'agent_error';
        }
        return ['code' => $code, 'message' => $code, 'at' => $at];
    }
}
