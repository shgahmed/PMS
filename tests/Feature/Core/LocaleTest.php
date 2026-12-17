<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_switch_language_via_session(): void
    {
        $this->post('/locale', ['locale' => 'en'])->assertRedirect();

        $this->get('/login')->assertOk()->assertSee('&quot;locale&quot;:&quot;en&quot;', false);
    }

    public function test_language_is_stored_on_user_profile(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/locale', ['locale' => 'en']);

        $this->assertSame('en', $user->fresh()->language);
    }

    public function test_unknown_locale_is_rejected(): void
    {
        $this->post('/locale', ['locale' => 'xx'])->assertSessionHasErrors('locale');
    }
}
