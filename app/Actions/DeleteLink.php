<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Link;
use App\Services\LinkCache;

class DeleteLink
{
    public function __construct(private LinkCache $cache) {}

    public function handle(Link $link): void
    {
        $code = $link->code;

        $link->delete();

        // Soft-deleted codes still 404 from the DB; drop the cache so a warm
        // hit cannot keep redirecting after delete.
        $this->cache->forget($code);
    }
}
