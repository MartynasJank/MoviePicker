<?php

use App\Services\MovieService;
use Illuminate\Support\Facades\Cache;
use Stevebauman\Location\Facades\Location;
use Stevebauman\Location\Position;

beforeEach(function () {
    Cache::flush();
    request()->headers->set('CF-Connecting-IP', '192.0.2.1');
});

it('uses a valid edge country without an external location lookup', function () {
    request()->headers->set('CF-IPCountry', 'us');
    Location::shouldReceive('get')->never();

    expect((new MovieService)->getUserCountry())->toBe('US');
});

it('caches a country lookup per visitor and expires it after one day', function () {
    Location::shouldReceive('get')->with('192.0.2.1')->twice()
        ->andReturn(tap(new Position, fn ($position) => $position->countryCode = 'US'), tap(new Position, fn ($position) => $position->countryCode = 'GB'));
    $service = new MovieService;

    expect($service->getUserCountry())->toBe('US');
    expect($service->getUserCountry())->toBe('US');
    $this->travel(25)->hours();
    expect($service->getUserCountry())->toBe('GB');
});

it('keeps location results separate for different visitors', function () {
    Location::shouldReceive('get')->with('192.0.2.1')->once()->andReturn(tap(new Position, fn ($position) => $position->countryCode = 'US'));
    Location::shouldReceive('get')->with('192.0.2.2')->once()->andReturn(tap(new Position, fn ($position) => $position->countryCode = 'LT'));
    $service = new MovieService;

    expect($service->getUserCountry())->toBe('US');
    request()->headers->set('CF-Connecting-IP', '192.0.2.2');
    expect($service->getUserCountry())->toBe('LT');
});

it('caches a fallback when a location provider fails', function () {
    Location::shouldReceive('get')->once()->andThrow(new RuntimeException('Timeout'));
    $service = new MovieService;

    expect($service->getUserCountry())->toBe('LT');
    expect($service->getUserCountry())->toBe('LT');
});

it('ignores unknown or malformed edge country values', function (string $edge) {
    request()->headers->set('CF-IPCountry', $edge);
    Location::shouldReceive('get')->once()->andReturn(false);

    expect((new MovieService)->getUserCountry())->toBe('LT');
})->with(['XX', 'T1', 'USA', '']);
