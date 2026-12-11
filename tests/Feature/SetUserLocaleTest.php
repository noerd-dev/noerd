<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Models\SetupLanguage;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('ZZLOCALE');
    Route::middleware('web')->get('/zz-locale', fn(): string => app()->getLocale());
});

it('runs in the language of the person', function (): void {
    $this->user->locale = 'de';

    $this->get('/zz-locale')->assertSeeText('de');
});

it('falls back to the default language once the tenant no longer offers theirs', function (): void {
    $this->user->locale = 'en';
    SetupLanguage::query()->where('code', 'de')->firstOrFail()->update(['is_default' => true, 'is_active' => true]);
    SetupLanguage::query()->where('code', 'en')->firstOrFail()->update(['is_active' => false]);

    $this->get('/zz-locale')->assertContent('de');

    // Their choice is kept for a tenant that offers it.
    expect($this->user->fresh()->locale)->toBe('en');
});

it('keeps the language of the person where no languages are set up', function (): void {
    $this->user->locale = 'en';
    SetupLanguage::query()->toBase()->delete();

    $this->get('/zz-locale')->assertContent('en');
});
