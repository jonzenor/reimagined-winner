<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailCaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_is_stored_lowercase(): void
    {
        $user = User::factory()->create(['email' => 'Mixed.Case@Example.COM']);

        $this->assertSame('mixed.case@example.com', $user->fresh()->email);
    }

    public function test_user_can_log_in_with_a_differently_cased_email(): void
    {
        User::factory()->create(['email' => 'person@example.com']);

        $this->post('/login', [
            'email' => 'Person@Example.COM',
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
    }
}
