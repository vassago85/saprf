<?php

use App\Services\GearNormaliser;

it('returns the canonical name for an alias', function () {
    expect(app(GearNormaliser::class)->normalise('scope_brand', 'AKRA'))->toBe('Akra Optics');
});

it('folds case and whitespace before the alias lookup', function () {
    expect(app(GearNormaliser::class)->normalise('scope_brand', '  akra   optics '))->toBe('Akra Optics');
});

it('title-cases an unknown value', function () {
    expect(app(GearNormaliser::class)->normalise('powder', 'varget'))->toBe('Varget');
});

it('returns null for null and blank values', function () {
    $normaliser = app(GearNormaliser::class);

    expect($normaliser->normalise('powder', null))->toBeNull()
        ->and($normaliser->normalise('powder', '   '))->toBeNull();
});
