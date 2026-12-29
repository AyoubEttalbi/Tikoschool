<?php

use App\Models\User;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/*
 * « 419 PAGE EXPIRED » on 29 Dec 2026. CSRF checks are off under tests, so the refusal is
 * thrown by a route here; what is tested is how the app answers it.
 */
beforeEach(function () {
    Route::middleware('web')->post('/_expired', fn () => throw new TokenMismatchException('CSRF token mismatch.'));
});

it('sends an expired login back to a fresh page with an explanation', function () {
    $this->from('/login')
        ->post('/_expired', [], ['X-Inertia' => 'true'])
        ->assertStatus(303)
        ->assertRedirect('/login')
        ->assertSessionHas('status', fn ($m) => str_contains($m, 'réessayer'));

    $this->get('/login')->assertOk()->assertInertia(
        fn ($page) => $page->where('status', fn ($m) => str_contains($m, 'réessayer'))
    );
});

it('keeps the plain 419 for API calls, where a redirect would look like success', function () {
    $this->postJson('/_expired')->assertStatus(419);
});

it('sends one connect request while another is still running', function () {
    config()->set('whatsapp.driver', 'evolution');
    config()->set('whatsapp.evolution.api_key', 'k');
    Http::fake(['*' => Http::response(['state' => 'connecting'])]);
    $admin = User::factory()->create(['role' => 'admin']);

    $running = Cache::lock('whatsapp:gateway:connecting', 25);
    $running->get();

    $this->actingAs($admin)->post(route('notifications.connect'))
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'déjà en cours'));
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/connect'));

    $running->release();

    // And the lock is given back, so the next genuine click works.
    foreach ([1, 2] as $_) {
        $this->actingAs($admin)->post(route('notifications.connect'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Connexion demandée'));
    }
});

it('raises the alarm when the gateway reconnects in circles', function (array $health, bool $alarm) {
    config()->set('whatsapp.driver', 'evolution');
    config()->set('whatsapp.evolution.api_key', 'k');
    Http::fake(['*' => Http::response(['state' => 'open'] + $health)]);

    $command = $this->artisan('notifications:health');
    $alarm ? $command->assertFailed() : $command->assertSuccessful();
})->with([
    'session open elsewhere' => [['lastCode' => 440, 'failures' => 1], true],
    'cannot stay connected' => [['lastCode' => 500, 'failures' => 5], true],
    'an ordinary drop' => [['lastCode' => 500, 'failures' => 1], false],
    'an older gateway' => [[], false],
]);
