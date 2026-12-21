<?php

declare(strict_types=1);

return [
    'routes' => false,
    'guard' => [],
    // Record usage only after the API has checked the network and request budgets.
    'last_used_at' => false,
    'expiration' => 90 * 24 * 60,
];
