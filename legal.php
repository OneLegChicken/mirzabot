<?php
function mirzaSourceUrl(): string
{
    $override = getenv('MIRZA_SOURCE_URL');
    if ($override && str_starts_with($override, 'https://') && filter_var($override, FILTER_VALIDATE_URL)) {
        return $override;
    }
    // git archive substitutes the commit hash for release and installer ZIPs.
    $revision = '$Format:%H$';
    $repo = 'https://github.com/OneLegChicken/mirzabot';
    return preg_match('/^[a-f0-9]{40}$/D', $revision) ? "$repo/tree/$revision" : $repo;
}

function mirzaLegalNotice(): string
{
    $source = htmlspecialchars(mirzaSourceUrl(), ENT_QUOTES, 'UTF-8');
    return '© 2025 <a href="https://github.com/mahdiMGF2/mirzabot">MirzaBot</a> and contributors'
        . ' · Modified by OneLegChicken (2026-12-23)'
        . ' · <a href="' . $source . '">Source code / کد منبع</a>'
        . ' · <a href="https://github.com/OneLegChicken/mirzabot/blob/main/LICENSE">AGPL-3.0</a>'
        . ' · <a href="https://github.com/OneLegChicken/mirzabot/blob/main/NOTICE">Additional terms</a>'
        . ' · No warranty';
}
