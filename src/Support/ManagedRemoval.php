<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Support;

/** @internal */
enum ManagedRemoval
{
    case Deleted;
    case Absent;
    case Unverified;
}
