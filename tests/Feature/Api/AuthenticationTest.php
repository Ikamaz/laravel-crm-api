<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_a_member_and_returns_a_bearer_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Irakli Mazmishvili',
            'email' => 'irakli@example.com',
            'password' => 'strong-password-123',
            'password_confirmation' => 'strong-password-123',
            'role' => 'admin',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.email', 'irakli@example.com')
            ->assertJsonPath('data.role', 'member')
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonStructure([
                'data' => ['id', 'name', 'email', 'role', 'created_at'],
                'token',
                'token_type',
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'irakli@example.com',
            'role' => 'member',
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_registration_validates_email_uniqueness_and_password_confirmation(): void
    {
        User::factory()->create(['email' => 'existing@example.com']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Test User',
            'email' => 'existing@example.com',
            'password' => 'strong-password-123',
            'password_confirmation' => 'different-password-123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_returns_a_token_for_valid_credentials(): void
    {
        User::factory()->create([
            'email' => 'member@example.com',
            'password' => 'strong-password-123',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'member@example.com',
            'password' => 'strong-password-123',
        ])
            ->assertOk()
            ->assertJsonPath('data.email', 'member@example.com')
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['id', 'name', 'email', 'role'], 'token']);
    }

    public function test_login_rejects_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'member@example.com',
            'password' => 'strong-password-123',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'member@example.com',
            'password' => 'incorrect-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_authenticated_user_can_retrieve_their_profile(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-device')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.role', 'member');
    }

    public function test_guest_cannot_retrieve_the_authenticated_profile(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_current_access_token(): void
    {
        $user = User::factory()->create();
        $currentToken = $user->createToken('current-device');
        $otherToken = $user->createToken('other-device');

        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logged out successfully.');

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $currentToken->accessToken->id,
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $otherToken->accessToken->id,
        ]);
    }

    public function test_personal_access_tokens_expire_after_the_configured_lifetime(): void
    {
        $this->assertSame(60 * 24 * 30, config('sanctum.expiration'));

        config(['sanctum.expiration' => 1]);

        $user = User::factory()->create([
            'email' => 'token-expiry@example.com',
            'password' => 'strong-password-123',
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'token-expiry@example.com',
            'password' => 'strong-password-123',
        ])->assertOk();

        $token = $login->json('token');
        $accessToken = $user->tokens()->latest('id')->first();

        $this->assertNotEmpty($token);
        $this->assertNotNull($accessToken?->expires_at);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        $this->travel(2)->minutes();
        $this->assertTrue($accessToken->expires_at->isPast());
        Auth::forgetGuards();

        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_token_issuance_fails_closed_when_expiration_is_not_positive(): void
    {
        config(['sanctum.expiration' => 0]);

        User::factory()->create([
            'email' => 'invalid-expiration@example.com',
            'password' => 'strong-password-123',
        ]);

        $this->withoutExceptionHandling();

        try {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'invalid-expiration@example.com',
                'password' => 'strong-password-123',
            ]);

            $this->fail('Token issuance should fail when the expiration is not positive.');
        } catch (LogicException $exception) {
            $this->assertSame(
                'SANCTUM_TOKEN_EXPIRATION must be a positive integer number of minutes.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_global_sanctum_expiration_rejects_tokens_without_an_explicit_expiry(): void
    {
        config(['sanctum.expiration' => 1]);
        Auth::forgetGuards();

        $user = User::factory()->create();
        $token = $user->createToken('legacy-device')->plainTextToken;

        $this->assertNull($user->tokens()->latest('id')->first()?->expires_at);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        $this->travel(2)->minutes();
        Auth::forgetGuards();

        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_login_is_rate_limited_after_five_attempts_from_the_same_ip(): void
    {
        User::factory()->create([
            'email' => 'rate-limit@example.com',
            'password' => 'strong-password-123',
        ]);

        $credentials = [
            'email' => 'rate-limit@example.com',
            'password' => 'incorrect-password',
        ];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', $credentials)
                ->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', $credentials)
            ->assertStatus(429);
    }

    public function test_registration_is_rate_limited_after_five_attempts_from_the_same_ip(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/auth/register', [
                'name' => 'Rate Limit User',
                'email' => "rate-limit-{$attempt}@example.com",
                'password' => 'strong-password-123',
                'password_confirmation' => 'strong-password-123',
            ])->assertCreated();
        }

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Rate Limit User',
            'email' => 'rate-limit-six@example.com',
            'password' => 'strong-password-123',
            'password_confirmation' => 'strong-password-123',
        ])->assertStatus(429);

        $this->assertDatabaseCount('users', 5);
    }
}
