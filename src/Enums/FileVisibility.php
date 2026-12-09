<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Enums;

enum FileVisibility: string
{
    case Public = 'public';
    case Private = 'private';
}
