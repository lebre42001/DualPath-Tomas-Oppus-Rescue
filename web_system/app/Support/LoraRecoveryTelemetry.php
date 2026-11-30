<?php

namespace App\Support;

use App\Models\LoraNodeState;
use Carbon\CarbonInterface;

class LoraRecoveryTelemetry
{
    public const PROTOCOL = 'watchdog-v1';

    public static function rules(): array
    {
        return [
            'recovery_protocol' => ['required_with:recovery_state,reset_reason,recovery_count,radio_recovery_count', 'string', 'in:watchdog-v1'],
            'recovery_state' => ['required_with:recovery_protocol', 'string', 'in:ready,radio_retry,limited,watchdog_error,storage_error'],
            'reset_reason' => ['required_with:recovery_protocol', 'string', 'in:power_on,external,software,panic,int_wdt,task_wdt,other_wdt,brownout,deep_sleep,unknown'],
            'recovery_count' => ['required_with:recovery_protocol', 'integer', 'between:0,4294967295'],
            'radio_recovery_count' => ['required_with:recovery_protocol', 'integer', 'between:0,4294967295'],
        ];
    }

    public static function attributes(array $data, ?LoraNodeState $previous, CarbonInterface $receivedAt): array
    {
        if (($data['recovery_protocol'] ?? null) !== self::PROTOCOL) {
            // An older heartbeat cannot advertise support on behalf of new firmware.
            return array_fill_keys(['recovery_protocol', 'recovery_state', 'reset_reason', 'recovery_count',
                'radio_recovery_count', 'recovery_reported_at', 'recovery_observed_at'], null);
        }

        $count = (int) $data['recovery_count'];
        $observedAt = null;
        if ($previous?->recovery_protocol === self::PROTOCOL && $previous->recovery_count !== null) {
            // First receipt of a nonzero lifetime count is historical, not a new reboot.
            $observedAt = $count > $previous->recovery_count ? $receivedAt
                : ($count === $previous->recovery_count ? $previous->recovery_observed_at : null);
        }

        return [
            'recovery_protocol' => self::PROTOCOL, 'recovery_state' => $data['recovery_state'],
            'reset_reason' => $data['reset_reason'], 'recovery_count' => $count,
            'radio_recovery_count' => (int) $data['radio_recovery_count'],
            'recovery_reported_at' => $receivedAt, 'recovery_observed_at' => $observedAt,
        ];
    }

    public static function summary(?LoraNodeState $state): array
    {
        $reported = $state?->recovery_protocol === self::PROTOCOL && $state->recovery_reported_at !== null;
        $fresh = $reported && $state->recovery_reported_at->greaterThanOrEqualTo(now()->subSeconds(LoraMeshNodeDirectory::NODE_TIMEOUT_SECONDS));
        $label = $reported ? match ($state->recovery_state) {
            'ready' => 'Ready', 'radio_retry' => 'Radio retry', 'limited' => 'Recovery limited',
            'watchdog_error' => 'Watchdog issue', 'storage_error' => 'Storage issue', default => 'Not reported',
        } : 'Not reported';
        $badge = $tone = null;
        if ($fresh && $state->recovery_state !== 'ready') {
            $badge = $label;
            $tone = $state->recovery_state === 'storage_error' ? 'red' : 'amber';
        } elseif ($fresh && $state->recovery_observed_at?->greaterThanOrEqualTo(now()->subSeconds(120))) {
            $badge = 'Auto restart';
            $tone = 'blue';
        }

        return [
            'reported' => $reported, 'fresh' => (bool) $fresh, 'label' => $label,
            'reported_at' => $state?->recovery_reported_at, 'observed_at' => $state?->recovery_observed_at,
            'badge' => $badge, 'tone' => $tone,
            'badge_title' => $badge === 'Auto restart'
                ? 'Automatic restart count increased since the previous reading; restart time is not measured.'
                : 'Last reported recovery state; check connection status separately.',
            'reset_reason' => ! $reported ? 'Not reported' : match ($state->reset_reason) {
                'power_on' => 'Power on', 'external' => 'External reset', 'software' => 'Software restart',
                'panic' => 'System fault', 'int_wdt' => 'Interrupt watchdog', 'task_wdt' => 'Task watchdog',
                'other_wdt' => 'Watchdog', 'brownout' => 'Low voltage', 'deep_sleep' => 'Wake from sleep', default => 'Unknown',
            },
            'auto_restarts' => $reported ? $state->recovery_count : null,
            'radio_retries' => $reported ? $state->radio_recovery_count : null,
        ];
    }
}
