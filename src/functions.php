<?php

declare(strict_types=1);

namespace Naf\Cache;

use function Naf\app;

/** Access the configured default cache or a named pool. */
function cache(?string $name = null): Cache
{
    return app()->container()->get(CacheManager::class)->pool($name);
}
