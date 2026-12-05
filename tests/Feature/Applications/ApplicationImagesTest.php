<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Platform\Applications\Actions\DeleteApplicationImage;
use Platform\Applications\Actions\UploadApplicationImage;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    config(['app.url' => 'https://api.aetherhub.es']);
    $this->applicationsAdmin = UserFactory::new()->admin()->create();
    Auth::forgetGuards();
    $this->actingAs($this->applicationsAdmin, 'web')->withSession(['session_version' => $this->applicationsAdmin->session_version]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.40']);
});

it('sube el icono de una aplicación, guarda el fichero en disco local, devuelve el payload de administración y audita', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);
    UserApplicationFactory::new()->granted()->activated()->create(['application_id' => $application->id]);
    $file = UploadedFile::fake()->image('icon.png', 128, 128);
    $expectedHash = substr(hash('sha256', (string) $file->get()), 0, 8);
    $expectedPath = "applications/{$application->id}/icon-{$expectedHash}.png";
    $expectedUrl = "https://api.aetherhub.es/api/v1/applications/flowt/images/icon?v={$expectedHash}";

    $response = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => $file,
    ], ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('application.icon_url', $expectedUrl)
        ->assertJsonPath('application.users_granted_count', 1)
        ->assertJsonPath('application.users_activated_count', 1);

    $show = $this->getJson('/api/v1/admin/applications/'.$application->id)->assertOk();
    expect($response->json())->toBe($show->json())
        ->and(Storage::disk('local')->exists($expectedPath))->toBeTrue()
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe([$expectedPath])
        ->and($application->fresh()->icon_url)->toBe($expectedUrl);

    $entry = AuditEntry::firstOrFail();
    expect($entry->action)->toBe('applications.image.uploaded')
        ->and($entry->actor_user_id)->toBe($this->applicationsAdmin->id)
        ->and($entry->target_type)->toBe($application->getMorphClass())
        ->and($entry->target_id)->toBe($application->id)
        ->and($entry->ip_address)->toBe('192.0.2.40')
        ->and($entry->metadata)->toBe(['kind' => 'icon']);
});

it('sube el fondo conservando el resto de public_config y admite JPEG y WebP hasta 3 MB', function () {
    $application = ApplicationFactory::new()->create([
        'key' => 'zenith',
        'public_config' => (object) [
            'hubStatus' => 'beta',
            'theme' => (object) ['accent' => '#22c55e'],
        ],
    ]);

    $jpeg = UploadedFile::fake()->image('bg.jpg', 300, 200)->size(2048);
    $jpegHash = substr(hash('sha256', (string) $jpeg->get()), 0, 8);
    $jpegPath = "applications/{$application->id}/background-{$jpegHash}.jpg";
    $jpegUrl = "https://api.aetherhub.es/api/v1/applications/zenith/images/background?v={$jpegHash}";

    $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => $jpeg,
    ], ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('application.public_config.hubStatus', 'beta')
        ->assertJsonPath('application.public_config.theme.accent', '#22c55e')
        ->assertJsonPath('application.public_config.backgroundImage', $jpegUrl);

    expect(Storage::disk('local')->exists($jpegPath))->toBeTrue();

    $webp = UploadedFile::fake()->image('bg.webp', 320, 180);
    $webpHash = substr(hash('sha256', (string) $webp->get()), 0, 8);
    $webpPath = "applications/{$application->id}/background-{$webpHash}.webp";
    $webpUrl = "https://api.aetherhub.es/api/v1/applications/zenith/images/background?v={$webpHash}";

    $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => $webp,
    ], ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('application.public_config.hubStatus', 'beta')
        ->assertJsonPath('application.public_config.backgroundImage', $webpUrl);

    expect(Storage::disk('local')->exists($jpegPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($webpPath))->toBeTrue();
});

it('reemplaza la imagen anterior del mismo tipo sin afectar al otro tipo ni borrar si el contenido es idéntico', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);

    $bg = UploadedFile::fake()->image('bg.jpg', 200, 100);
    $bgHash = substr(hash('sha256', (string) $bg->get()), 0, 8);
    $bgPath = "applications/{$application->id}/background-{$bgHash}.jpg";
    $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', ['image' => $bg], ['Accept' => 'application/json'])->assertOk();

    $firstIcon = UploadedFile::fake()->image('icon1.png', 64, 64);
    $firstHash = substr(hash('sha256', (string) $firstIcon->get()), 0, 8);
    $firstPath = "applications/{$application->id}/icon-{$firstHash}.png";
    $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', ['image' => $firstIcon], ['Accept' => 'application/json'])->assertOk();

    $secondIcon = UploadedFile::fake()->image('icon2.jpg', 128, 128);
    $secondHash = substr(hash('sha256', (string) $secondIcon->get()), 0, 8);
    $secondPath = "applications/{$application->id}/icon-{$secondHash}.jpg";
    $secondUrl = "https://api.aetherhub.es/api/v1/applications/flowt/images/icon?v={$secondHash}";

    $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', ['image' => $secondIcon], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('application.icon_url', $secondUrl);

    expect(Storage::disk('local')->exists($firstPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($secondPath))->toBeTrue()
        ->and(Storage::disk('local')->exists($bgPath))->toBeTrue();

    // Re-subir exactamente el mismo contenido mantiene el fichero intacto.
    $sameIcon = UploadedFile::fake()->createWithContent('copy.jpg', (string) $secondIcon->get());
    $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', ['image' => $sameIcon], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('application.icon_url', $secondUrl);

    expect(Storage::disk('local')->exists($secondPath))->toBeTrue();
});

it('borra el icono y el fondo limpiando el disco, los campos y auditando', function () {
    $application = ApplicationFactory::new()->create([
        'key' => 'flowt',
        'public_config' => (object) ['hubStatus' => 'active'],
    ]);

    $icon = UploadedFile::fake()->image('icon.png', 64, 64);
    $bg = UploadedFile::fake()->image('bg.jpg', 120, 80);
    $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', ['image' => $icon], ['Accept' => 'application/json'])->assertOk();
    $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', ['image' => $bg], ['Accept' => 'application/json'])->assertOk();

    $deleteIcon = $this->deleteJson('/api/v1/admin/applications/'.$application->id.'/images/icon')
        ->assertOk()
        ->assertJsonPath('application.icon_url', null);

    expect($deleteIcon->json())->toBe($this->getJson('/api/v1/admin/applications/'.$application->id)->assertOk()->json());

    $deleteBg = $this->deleteJson('/api/v1/admin/applications/'.$application->id.'/images/background')
        ->assertOk()
        ->assertJsonPath('application.public_config.hubStatus', 'active');

    $decodedConfig = json_decode($deleteBg->getContent())->application->public_config;
    expect($decodedConfig)->toBeInstanceOf(stdClass::class)
        ->and(property_exists($decodedConfig, 'backgroundImage'))->toBeFalse()
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe([]);

    // Repetir el borrado cuando ya no hay imagen es idempotente y no duplica auditoría.
    $auditCountBeforeRepeat = AuditEntry::count();
    $this->deleteJson('/api/v1/admin/applications/'.$application->id.'/images/icon')->assertOk();
    $this->deleteJson('/api/v1/admin/applications/'.$application->id.'/images/background')->assertOk();

    expect(AuditEntry::count())->toBe($auditCountBeforeRepeat)
        ->and(AuditEntry::where('action', 'applications.image.deleted')->pluck('metadata')->all())
        ->toBe([['kind' => 'icon'], ['kind' => 'background']]);
});

it('conserva public_config como objeto vacío al borrar backgroundImage si era la única clave', function () {
    $application = ApplicationFactory::new()->create(['key' => 'empty-cfg', 'public_config' => (object) []]);
    $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => UploadedFile::fake()->image('bg.png', 80, 80),
    ], ['Accept' => 'application/json'])->assertOk();

    $response = $this->deleteJson('/api/v1/admin/applications/'.$application->id.'/images/background')->assertOk();
    expect(json_decode($response->getContent())->application->public_config)->toBeInstanceOf(stdClass::class)
        ->and((array) $application->fresh()->public_config)->toBe([]);
});

it('rechaza con 422 y mensaje en español ficheros ausentes, SVG, GIF, tamaño excesivo o dimensiones excesivas', function (string $kind, ?callable $makeFile, string $expectedSnippet) {
    $application = ApplicationFactory::new()->create();
    $payload = $makeFile !== null ? ['image' => $makeFile()] : [];

    $response = $this->post('/api/v1/admin/applications/'.$application->id.'/images/'.$kind, $payload, [
        'Accept' => 'application/json',
    ])->assertUnprocessable()->assertJsonValidationErrors('image');

    expect($response->json('errors.image.0'))->toContain($expectedSnippet)
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe([])
        ->and(AuditEntry::count())->toBe(0);
})->with([
    'sin fichero' => ['icon', null, 'seleccionar una imagen'],
    'SVG real' => ['icon', fn () => UploadedFile::fake()->createWithContent('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"></svg>'), 'PNG, JPEG o WebP'],
    'SVG renombrado a PNG' => ['icon', fn () => UploadedFile::fake()->createWithContent('fake.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'PNG, JPEG o WebP'],
    'GIF animado' => ['icon', fn () => UploadedFile::fake()->image('anim.gif', 64, 64), 'PNG, JPEG o WebP'],
    'icono mayor de 1 MB' => ['icon', fn () => UploadedFile::fake()->image('big.png', 100, 100)->size(1025), '1 MB'],
    'fondo mayor de 3 MB' => ['background', fn () => UploadedFile::fake()->image('big.jpg', 100, 100)->size(3073), '3 MB'],
    'ancho mayor de 2048' => ['icon', fn () => UploadedFile::fake()->image('wide.png', 2049, 100), '2048×2048'],
    'alto mayor de 2048' => ['background', fn () => UploadedFile::fake()->image('tall.png', 100, 2049), '2048×2048'],
]);

it('responde 403 si el usuario autenticado no es administrador', function () {
    $application = ApplicationFactory::new()->create();
    $regularUser = UserFactory::new()->create();
    Auth::forgetGuards();
    $this->actingAs($regularUser, 'web')->withSession(['session_version' => $regularUser->session_version]);

    $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => UploadedFile::fake()->image('icon.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertForbidden();

    $this->deleteJson('/api/v1/admin/applications/'.$application->id.'/images/icon')->assertForbidden();

    expect(Storage::disk('local')->files("applications/{$application->id}"))->toBe([])
        ->and(AuditEntry::count())->toBe(0);
});

it('sirve públicamente la imagen sin sesión con las cabeceras del contrato y 404 cuando no existe', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);
    $icon = UploadedFile::fake()->image('icon.png', 64, 64);
    $expectedBytes = (string) $icon->get();

    $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => $icon,
    ], ['Accept' => 'application/json'])->assertOk();

    // Cerrar sesión por completo para comprobar acceso público real.
    Auth::guard('web')->logout();
    Auth::forgetGuards();
    $this->flushSession();
    expect(Auth::check())->toBeFalse();

    $response = $this->get('/api/v1/applications/flowt/images/icon');
    $response->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'");

    $cacheControl = (string) $response->headers->get('Cache-Control');
    expect($cacheControl)
        ->toContain('public')
        ->toContain('max-age=31536000')
        ->toContain('immutable')
        ->not->toContain('private')
        ->not->toContain('no-cache')
        ->not->toContain('no-store')
        ->and($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);

    /** @var BinaryFileResponse $binary */
    $binary = $response->baseResponse;
    expect(file_get_contents($binary->getFile()->getPathname()))->toBe($expectedBytes);

    // Sin fondo subido responde 404; aplicación inexistente o clave inválida también responden 404.
    $this->get('/api/v1/applications/flowt/images/background')->assertNotFound()->assertJsonStructure(['message']);
    $this->get('/api/v1/applications/no-existe/images/icon')->assertNotFound()->assertJsonStructure(['message']);
    $this->get('/api/v1/applications/Bad_Key/images/icon')->assertNotFound();
    $this->get('/api/v1/applications/a/images/icon')->assertNotFound();
});

it('responde 404 con tipo de imagen desconocido o identificador inválido', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);

    $this->post('/api/v1/admin/applications/'.$application->id.'/images/logo', [
        'image' => UploadedFile::fake()->image('logo.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertNotFound();

    $this->deleteJson('/api/v1/admin/applications/'.$application->id.'/images/banner')->assertNotFound();
    $this->get('/api/v1/applications/flowt/images/logo')->assertNotFound();

    $this->post('/api/v1/admin/applications/not-a-uuid/images/icon', [
        'image' => UploadedFile::fake()->image('icon.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertNotFound();

    $this->deleteJson('/api/v1/admin/applications/019a0000-0000-7000-8000-000000000001/images/icon')->assertNotFound();
});

it('revierte la subida en base de datos y borra el fichero huérfano si falla la auditoría', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);
    $actor = $this->applicationsAdmin;
    $file = UploadedFile::fake()->image('icon.png', 64, 64);

    $this->mock(RecordAuditEntry::class, function ($mock): void {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de auditoría simulado.'));
    });

    expect(fn () => app(UploadApplicationImage::class)->execute($application, ApplicationImageKind::ICON, $file, $actor))
        ->toThrow(RuntimeException::class, 'Fallo de auditoría simulado.');

    expect($application->fresh()->icon_url)->toBeNull()
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe([]);
});

it('revierte el borrado en base de datos y conserva el fichero si falla la auditoría', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);
    $actor = $this->applicationsAdmin;
    $file = UploadedFile::fake()->image('icon.png', 64, 64);

    $uploaded = app(UploadApplicationImage::class)->execute($application, ApplicationImageKind::ICON, $file, $actor);
    $storedFiles = Storage::disk('local')->files("applications/{$application->id}");
    expect($storedFiles)->toHaveCount(1);

    $this->mock(RecordAuditEntry::class, function ($mock): void {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de auditoría al borrar.'));
    });

    expect(fn () => app(DeleteApplicationImage::class)->execute($uploaded, ApplicationImageKind::ICON, $actor))
        ->toThrow(RuntimeException::class, 'Fallo de auditoría al borrar.');

    expect($application->fresh()->icon_url)->toBe($uploaded->icon_url)
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe($storedFiles);
});
