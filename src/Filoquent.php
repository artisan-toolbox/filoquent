<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent;

use ArtisanToolbox\Maintainer\Versionable\Contracts\Versionable;
use ArtisanToolbox\Maintainer\Versionable\Contracts\WithReadmeHead;
use ArtisanToolbox\Maintainer\Versionable\Readme\Badge;
use ArtisanToolbox\Maintainer\Versionable\Readme\Head;

class Filoquent implements Versionable, WithReadmeHead
{
    public const string VERSION = '1.0.0-beta.10';

    /** @return array{from_model: string, from_column: string, to_model: string, to_column: string, disk?: string, base_path?: string} */
    public static function ownerAlias(string $fromModel, string $fromColumn, string $toModel, string $toColumn, ?string $disk = null, ?string $basePath = null): array
    {
        $alias = ['from_model' => $fromModel, 'from_column' => $fromColumn, 'to_model' => $toModel, 'to_column' => $toColumn];

        if ($disk !== null) {
            $alias['disk'] = $disk;
        }

        if ($basePath !== null) {
            $alias['base_path'] = $basePath;
        }

        return $alias;
    }

    public function readmeHead(): Head
    {
        return (new Head)
            ->withLogo(src: 'logo/filoquent-icon.svg', alt: '', width: 88)
            ->withTitle('Filoquent')
            ->withDescription('File attributes for Eloquent with upload variants and indexed storage ownership.')
            ->addBadge(Badge::releaseVersion('https://github.com/artisan-toolbox/filoquent/releases'))
            ->addBadge(Badge::make(
                link: 'https://packagist.org/packages/artisan-toolbox/filoquent',
                imgSrc: 'https://img.shields.io/badge/Packagist-F28D1A?style=flat-square&logo=packagist&logoColor=white',
                imgAlt: 'Packagist',
            ))
            ->addBadge(Badge::make(
                link: 'https://atb.dev.br/packages/filoquent/#requirements',
                imgSrc: 'https://img.shields.io/badge/PHP-%5E8.5-777BB4?style=flat-square',
                imgAlt: 'PHP',
            ))
            ->addBadge(Badge::make(
                link: 'https://atb.dev.br/packages/filoquent/#requirements',
                imgSrc: 'https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square',
                imgAlt: 'Laravel',
            ))
            ->addBadge(Badge::make(
                link: 'https://github.com/artisan-toolbox/filoquent/actions/workflows/tests.yml?query=branch%3A1.x',
                imgSrc: 'https://img.shields.io/github/actions/workflow/status/artisan-toolbox/filoquent/tests.yml?branch=1.x&label=Tests&style=flat-square',
                imgAlt: 'Tests',
            ))
            ->addBadge(Badge::make(
                link: 'https://atb.dev.br/packages/filoquent/',
                imgSrc: 'https://img.shields.io/badge/Docs-Read-blue?style=flat-square',
                imgAlt: 'Docs',
            ));
    }
}
