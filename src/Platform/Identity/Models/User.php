<?php

namespace Platform\Identity\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string|null $password
 * @property UserStatus $status
 * @property UserRole $role
 * @property int $session_version
 * @property Carbon|null $last_login_at
 * @property Carbon|null $created_at
 * @property Carbon|null $deleted_at
 */
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasUuidV7, Notifiable, SoftDeletes;

    /** @var array<string, mixed> */
    protected $attributes = [
        'session_version' => 0,
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::deleting(function (User $user) {
            $user->incrementQuietly('session_version');
            $user->status = UserStatus::DELETED;
            $user->saveQuietly();
        });

        static::restoring(function (User $user) {
            $user->incrementQuietly('session_version');
            $user->status = UserStatus::DISABLED;
            $user->saveQuietly();
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'avatar_url',
        'password',
        'status',
        'role',
        'last_login_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'session_version',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'role' => UserRole::class,
            'session_version' => 'integer',
        ];
    }

    /**
     * Normalizar correo a minusculas y sin espacios perimetrales.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => strtolower(trim($value)),
        );
    }

    /** @return HasMany<UserIdentity, $this> */
    public function identities(): HasMany
    {
        return $this->hasMany(UserIdentity::class);
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::ACTIVE;
    }

    public function isDisabled(): bool
    {
        return $this->status === UserStatus::DISABLED;
    }

    public function isDeleted(): bool
    {
        return $this->status === UserStatus::DELETED;
    }
}
