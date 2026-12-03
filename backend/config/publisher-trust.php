<?php

return [
    'overreport_deliveries' => 3,
    'overreport_minutes' => 10,
    'invalid_minutes' => 15,
    'invalid_minimum_sample' => 200,
    'invalid_pause_percent' => 30,
    'suspicious_reasons' => ['delivery_server_mismatch', 'player_session_server_mismatch', 'displayed_before_delivery', 'displayed_after_token_expiry', 'received_before_display', 'impressions_exceed_recent_online_players', 'player_frequency_cap_exceeded'],
];
