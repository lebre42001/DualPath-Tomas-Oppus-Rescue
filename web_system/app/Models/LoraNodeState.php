<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoraNodeState extends Model
{
    protected $fillable = [
        'node_id',
        'gateway_id',
        'last_seen_at',
        'last_known_route',
        'known_peers',
        'battery',
        'hop',
        'ttl',
        'rssi',
        'last_packet_type',
        'snr',
        'round_trip_ms',
        'round_trip_sample',
        'round_trip_measured_at',
        'blocked_submissions',
        'radio_rejections',
        'guard_boot',
        'radio_auth',
        'guard_reported_at',
        'restart_protocol',
        'recovery_protocol',
        'recovery_state',
        'reset_reason',
        'recovery_count',
        'radio_recovery_count',
        'recovery_reported_at',
        'recovery_observed_at',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'known_peers' => 'array',
            'snr' => 'float',
            'round_trip_ms' => 'integer',
            'round_trip_measured_at' => 'datetime',
            'blocked_submissions' => 'integer',
            'radio_rejections' => 'integer',
            'guard_reported_at' => 'datetime',
            'recovery_count' => 'integer',
            'radio_recovery_count' => 'integer',
            'recovery_reported_at' => 'datetime',
            'recovery_observed_at' => 'datetime',
        ];
    }
}
