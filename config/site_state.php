<?php
// config/site_state.php — Whether the site is live, plus the helper that saves one setting.

const SITE_STATES = ['setup', 'live', 'paused'];

function siteState(): string {
    $state = settings()['site_state'] ?? 'live';
    return in_array($state, SITE_STATES, true) ? $state : 'live';
}

function saveSetting(string $key, string $value): void {
    db()->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

// Customers see a simple page while a site is being set up or is paused
function showSiteGate(string $base): void {
    $state = siteState();
    if ($state === 'live') return;
    http_response_code(503);
    header('Retry-After: 3600');
    require __DIR__ . '/../partials/site_closed.php';
    exit;
}
