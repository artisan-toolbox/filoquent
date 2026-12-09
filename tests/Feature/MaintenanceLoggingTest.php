<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

it('rejects a reader selector before starting any maintenance', function (string $command): void {
    expect(Artisan::call($command, ['--connection' => 'testing::read']))->toBe(2)
        ->and(Schema::hasTable('filoquent_quarantine'))->toBeFalse()
        ->and(Schema::hasTable('filoquent_assetless'))->toBeFalse();
})->with(['filoquent:gc', 'filoquent:verify-quarantine', 'filoquent:prune', 'filoquent:health', 'filoquent:status']);

it('stops an applied health check when its start cannot be logged', function (): void {
    Log::shouldReceive('info')->once()->andThrow(new RuntimeException('Private logger transport detail.'));
    expect(Artisan::call('filoquent:health', ['--apply' => true]))->toBe(1)
        ->and(Artisan::output())->not->toContain('Private logger transport detail.')
        ->and(Schema::hasTable('filoquent_assetless'))->toBeFalse();
});
