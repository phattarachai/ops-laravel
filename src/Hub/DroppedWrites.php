<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Carbon\CarbonImmutable;

/** Writes an app lost since the hub last asked, and the first and last minute they belonged to. */
final readonly class DroppedWrites
{
    public function __construct(
        public int $count = 0,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
    ) {}
}
