<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'apple_id'])]
#[Hidden(['password', 'remember_token', 'apple_refresh_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'apple_refresh_token' => 'encrypted',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(Template::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }

    public function aiProfiles(): HasMany
    {
        return $this->hasMany(AiProfile::class);
    }

    public function aiDays(): HasMany
    {
        return $this->hasMany(AiDay::class);
    }

    public function aiHypotheses(): HasMany
    {
        return $this->hasMany(AiHypothesis::class);
    }

    public function aiYears(): HasMany
    {
        return $this->hasMany(AiYear::class);
    }

    public function healthDays(): HasMany
    {
        return $this->hasMany(HealthDay::class);
    }

    /** The newest profile version, or null before one has been seeded. */
    public function currentAiProfile(): ?AiProfile
    {
        return $this->aiProfiles()->latest('id')->first();
    }

    /**
     * The AI companion sends the whole journal to Anthropic, so it is opt-in
     * per account through AI_USER_EMAILS — never on for anyone by default.
     */
    public function aiEnabled(): bool
    {
        return config('services.anthropic.key') !== null
            && in_array(strtolower($this->email), config('services.anthropic.users'), true);
    }
}
