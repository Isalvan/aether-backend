<?php

namespace Platform\Applications\Models;

use Database\Factories\ApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Applications\ApplicationImageStorage;
use Platform\Applications\CatalogFrontends;
use Platform\Applications\Enums\ApplicationAvailability;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\System\Traits\HasUuidV7;
use stdClass;

/**
 * @property string $id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property string|null $icon_url
 * @property string|null $frontend_url
 * @property string|null $version
 * @property ApplicationStatus $status
 * @property ApplicationAvailability $availability
 * @property bool $is_mandatory
 * @property stdClass $public_config
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property int $users_granted_count
 * @property int $users_activated_count
 */
class Application extends Model
{
    /** @use HasFactory<ApplicationFactory> */
    use HasFactory, HasUuidV7;

    protected $fillable = [
        'key', 'name', 'description', 'icon_url', 'frontend_url', 'version',
        'status', 'availability', 'is_mandatory', 'public_config',
    ];

    protected $attributes = [
        'status' => 'development',
        'availability' => 'restricted',
        'is_mandatory' => false,
        'public_config' => '{}',
    ];

    protected static function newFactory(): ApplicationFactory
    {
        return ApplicationFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(function (Application $application): void {
            if ($application->isDirty('key')) {
                throw new LogicException('La clave de una aplicación es inmutable.');
            }
        });

        // Las URLs de vuelta de Google y los orígenes CORS salen del catálogo (CatalogFrontends).
        // Un alta por SQL directo tarda como mucho la caché de CatalogFrontends (5 min) en contar.
        $forgetFrontends = static function (): void {
            DB::afterCommit(static fn () => CatalogFrontends::forget());
        };
        static::saved($forgetFrontends);
        static::deleted($forgetFrontends);

        static::deleted(function (Application $application): void {
            $applicationId = $application->id;
            DB::afterCommit(static function () use ($applicationId): void {
                app(ApplicationImageStorage::class)->deleteDirectory($applicationId);
            });
        });
    }

    protected function casts(): array
    {
        return [
            'status' => ApplicationStatus::class,
            'availability' => ApplicationAvailability::class,
            'is_mandatory' => 'boolean',
            'public_config' => 'object',
        ];
    }

    /** @return HasMany<UserApplication, $this> */
    public function userApplications(): HasMany
    {
        return $this->hasMany(UserApplication::class);
    }
}
