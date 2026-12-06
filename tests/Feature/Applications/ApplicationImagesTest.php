<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Platform\Applications\Actions\DeleteApplicationImage;
use Platform\Applications\Actions\UploadApplicationImage;
use Platform\Applications\ApplicationImageStorage;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Applications\Models\Application;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

function applicationImageVersionFromUrl(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return is_string($query['v'] ?? null) ? $query['v'] : '';
}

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

    $response = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => $file,
    ], ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('application.users_granted_count', 1)
        ->assertJsonPath('application.users_activated_count', 1);

    $url = (string) $response->json('application.icon_url');
    expect($url)->toMatch('#^https://api\.aetherhub\.es/api/v1/applications/flowt/images/icon\?v=[0-9a-f]{8}-[0-9a-f]{8}$#');

    $version = applicationImageVersionFromUrl($url);
    $expectedPath = "applications/{$application->id}/icon-{$version}.png";
    $storedBytes = (string) Storage::disk('local')->get($expectedPath);

    $show = $this->getJson('/api/v1/admin/applications/'.$application->id)->assertOk();
    expect($response->json())->toBe($show->json())
        ->and(Storage::disk('local')->exists($expectedPath))->toBeTrue()
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe([$expectedPath])
        ->and(explode('-', $version)[0])->toBe(substr(hash('sha256', $storedBytes), 0, 8))
        ->and($application->fresh()->icon_url)->toBe($url);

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

    $jpegResponse = $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => $jpeg,
    ], ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('application.public_config.hubStatus', 'beta')
        ->assertJsonPath('application.public_config.theme.accent', '#22c55e');

    $jpegUrl = (string) $jpegResponse->json('application.public_config.backgroundImage');
    expect($jpegUrl)->toMatch('#^https://api\.aetherhub\.es/api/v1/applications/zenith/images/background\?v=[0-9a-f]{8}-[0-9a-f]{8}$#');
    $jpegPath = "applications/{$application->id}/background-".applicationImageVersionFromUrl($jpegUrl).'.jpg';

    expect(Storage::disk('local')->exists($jpegPath))->toBeTrue();

    $webp = UploadedFile::fake()->image('bg.webp', 320, 180);

    $webpResponse = $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => $webp,
    ], ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('application.public_config.hubStatus', 'beta');

    $webpUrl = (string) $webpResponse->json('application.public_config.backgroundImage');
    expect($webpUrl)->toMatch('#^https://api\.aetherhub\.es/api/v1/applications/zenith/images/background\?v=[0-9a-f]{8}-[0-9a-f]{8}$#');
    $webpPath = "applications/{$application->id}/background-".applicationImageVersionFromUrl($webpUrl).'.webp';

    expect(Storage::disk('local')->exists($jpegPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($webpPath))->toBeTrue();
});

it('reemplaza la imagen anterior del mismo tipo sin afectar al otro tipo y genera una ruta única al resubir el mismo contenido', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);

    $bg = UploadedFile::fake()->image('bg.jpg', 200, 100);
    $bgResponse = $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', ['image' => $bg], ['Accept' => 'application/json'])->assertOk();
    $bgPath = "applications/{$application->id}/background-".applicationImageVersionFromUrl((string) $bgResponse->json('application.public_config.backgroundImage')).'.jpg';

    $firstIcon = UploadedFile::fake()->image('icon1.png', 64, 64);
    $firstResponse = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', ['image' => $firstIcon], ['Accept' => 'application/json'])->assertOk();
    $firstPath = "applications/{$application->id}/icon-".applicationImageVersionFromUrl((string) $firstResponse->json('application.icon_url')).'.png';

    $secondIcon = UploadedFile::fake()->image('icon2.jpg', 128, 128);
    $secondResponse = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', ['image' => $secondIcon], ['Accept' => 'application/json'])->assertOk();
    $secondUrl = (string) $secondResponse->json('application.icon_url');
    $secondVersion = applicationImageVersionFromUrl($secondUrl);
    $secondPath = "applications/{$application->id}/icon-{$secondVersion}.jpg";

    expect(Storage::disk('local')->exists($firstPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($secondPath))->toBeTrue()
        ->and(Storage::disk('local')->exists($bgPath))->toBeTrue();

    // Re-subir exactamente el mismo contenido genera una URL y nombre de objeto nuevos para evitar colisiones ABA.
    $sameIcon = UploadedFile::fake()->createWithContent('copy.jpg', (string) $secondIcon->get());
    $thirdResponse = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', ['image' => $sameIcon], ['Accept' => 'application/json'])->assertOk();
    $thirdUrl = (string) $thirdResponse->json('application.icon_url');
    $thirdVersion = applicationImageVersionFromUrl($thirdUrl);
    $thirdPath = "applications/{$application->id}/icon-{$thirdVersion}.jpg";

    expect($thirdUrl)->not->toBe($secondUrl)
        ->and($thirdPath)->not->toBe($secondPath)
        ->and(Storage::disk('local')->exists($secondPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($thirdPath))->toBeTrue()
        ->and(Storage::disk('local')->exists($bgPath))->toBeTrue();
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

it('rechaza con 422 y mensaje en español ficheros ausentes, SVG, GIF, tamaño excesivo, UPLOAD_ERR_INI_SIZE, dimensiones excesivas o imagen truncada', function (string $kind, ?callable $makeFile, string $expectedSnippet) {
    $application = ApplicationFactory::new()->create();
    $payload = $makeFile !== null ? ['image' => $makeFile()] : [];

    $response = $this->post('/api/v1/admin/applications/'.$application->id.'/images/'.$kind, $payload, [
        'Accept' => 'application/json',
    ])->assertUnprocessable()->assertJsonValidationErrors('image');

    expect(implode(' ', $response->json('errors.image')))->toContain($expectedSnippet)
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe([])
        ->and(AuditEntry::count())->toBe(0);
})->with([
    'sin fichero' => ['icon', null, 'seleccionar una imagen'],
    'SVG real' => ['icon', fn () => UploadedFile::fake()->createWithContent('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"></svg>'), 'PNG, JPEG o WebP'],
    // Fichero real (no fake): así el tipo se detecta por el contenido, como en producción, y no por la extensión.
    'SVG renombrado a PNG' => ['icon', function () {
        $path = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        return new UploadedFile($path, 'fake.png', null, null, true);
    }, 'PNG, JPEG o WebP'],
    'PNG truncado con cabecera forjada' => ['icon', function () {
        $path = tempnam(sys_get_temp_dir(), 'png');
        $ihdrData = pack('NNCCCCC', 64, 64, 8, 2, 0, 0, 0);
        $ihdrChunk = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
        file_put_contents($path, "\x89PNG\r\n\x1a\n".$ihdrChunk.'<script>alert(1)</script>');

        return new UploadedFile($path, 'forged.png', null, null, true);
    }, 'PNG, JPEG o WebP'],
    'GIF animado' => ['icon', fn () => UploadedFile::fake()->image('anim.gif', 64, 64), 'PNG, JPEG o WebP'],
    'icono mayor de 1 MB' => ['icon', fn () => UploadedFile::fake()->image('big.png', 100, 100)->size(1025), '1 MB'],
    'fondo mayor de 3 MB' => ['background', fn () => UploadedFile::fake()->image('big.jpg', 100, 100)->size(3073), '3 MB'],
    'icono rechazado por UPLOAD_ERR_INI_SIZE' => ['icon', fn () => new UploadedFile('', 'big.png', 'image/png', UPLOAD_ERR_INI_SIZE, true), '1 MB'],
    'fondo rechazado por UPLOAD_ERR_INI_SIZE' => ['background', fn () => new UploadedFile('', 'big.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true), '3 MB'],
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

    $upload = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => $icon,
    ], ['Accept' => 'application/json'])->assertOk();
    $version = applicationImageVersionFromUrl((string) $upload->json('application.icon_url'));
    $expectedBytes = (string) Storage::disk('local')->get("applications/{$application->id}/icon-{$version}.png");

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
    $decoded = @imagecreatefromstring($response->streamedContent());
    expect($cacheControl)
        ->toContain('public')
        ->toContain('max-age=31536000')
        ->toContain('immutable')
        ->not->toContain('private')
        ->not->toContain('no-cache')
        ->not->toContain('no-store')
        ->and($response->streamedContent())->toBe($expectedBytes)
        ->and($decoded)->toBeInstanceOf(GdImage::class)
        ->and(imagesx($decoded))->toBe(64)
        ->and(imagesy($decoded))->toBe(64);

    // Con el ?v= vigente sirve directamente 200 OK.
    $versionedResponse = $this->get('/api/v1/applications/flowt/images/icon?v='.$version)->assertOk();
    expect($versionedResponse->streamedContent())->toBe($expectedBytes);

    // Sin fondo subido responde 404; aplicación inexistente o clave inválida también responden 404.
    $this->get('/api/v1/applications/flowt/images/background')->assertNotFound()->assertJsonStructure(['message']);
    $this->get('/api/v1/applications/no-existe/images/icon')->assertNotFound()->assertJsonStructure(['message']);
    $this->get('/api/v1/applications/Bad_Key/images/icon')->assertNotFound();
    $this->get('/api/v1/applications/a/images/icon')->assertNotFound();
});

it('no emite Set-Cookie ni inicia sesión en la ruta pública incluso con Referer y Origin de un dominio stateful', function () {
    config(['sanctum.stateful' => ['localhost', 'localhost:5173', 'hub.aetherhub.es']]);
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);

    $upload = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => UploadedFile::fake()->image('icon.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertOk();
    $version = applicationImageVersionFromUrl((string) $upload->json('application.icon_url'));

    Auth::guard('web')->logout();
    Auth::forgetGuards();
    $this->flushSession();

    $response = $this->withHeaders([
        'Referer' => 'https://hub.aetherhub.es/',
        'Origin' => 'https://hub.aetherhub.es',
    ])->get('/api/v1/applications/flowt/images/icon?v='.$version)->assertOk();

    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
});

it('no sirve ficheros huérfanos si la URL guardada no casa y PATCH limpia los ficheros locales reemplazados o eliminados', function () {
    $application = ApplicationFactory::new()->create([
        'key' => 'flowt',
        'public_config' => (object) ['hubStatus' => 'active'],
    ]);

    $iconUpload = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => UploadedFile::fake()->image('icon.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertOk();
    $bgUpload = $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => UploadedFile::fake()->image('bg.jpg', 120, 80),
    ], ['Accept' => 'application/json'])->assertOk();

    $bgUrl = (string) $bgUpload->json('application.public_config.backgroundImage');
    $iconPath = "applications/{$application->id}/icon-".applicationImageVersionFromUrl((string) $iconUpload->json('application.icon_url')).'.png';
    $bgPath = "applications/{$application->id}/background-".applicationImageVersionFromUrl($bgUrl).'.jpg';

    // Aunque quede un fichero en disco, si la BD no apunta a una URL local válida o el ?v= no casa, GET devuelve 404.
    Application::query()->whereKey($application->id)->update(['icon_url' => null]);
    $this->get('/api/v1/applications/flowt/images/icon')->assertNotFound();

    Application::query()->whereKey($application->id)->update(['icon_url' => 'https://cdn.ejemplo/externo.png']);
    $this->get('/api/v1/applications/flowt/images/icon')->assertNotFound();

    Application::query()->whereKey($application->id)->update([
        'icon_url' => 'https://api.aetherhub.es/api/v1/applications/flowt/images/icon?v=deadbeef-deadbeef',
    ]);
    $this->get('/api/v1/applications/flowt/images/icon')->assertNotFound();

    // Restauramos el enlace válido y probamos que PATCH limpia el disco al cambiar a URL externa o null.
    Application::query()->whereKey($application->id)->update(['icon_url' => (string) $iconUpload->json('application.icon_url')]);
    $this->patchJson('/api/v1/admin/applications/'.$application->id, [
        'icon_url' => 'https://cdn.ejemplo/externo.png',
    ])->assertOk();

    expect(Storage::disk('local')->exists($iconPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($bgPath))->toBeTrue();
    $this->get('/api/v1/applications/flowt/images/icon')->assertNotFound();
    $this->get('/api/v1/applications/flowt/images/background')->assertOk();

    // Conservar la misma backgroundImage local mientras cambia otra clave de public_config mantiene el fichero.
    $this->patchJson('/api/v1/admin/applications/'.$application->id, [
        'public_config' => (object) ['hubStatus' => 'beta', 'backgroundImage' => $bgUrl],
    ])->assertOk();
    expect(Storage::disk('local')->exists($bgPath))->toBeTrue();

    // Retirar backgroundImage mediante PATCH elimina los ficheros gestionados del fondo.
    $this->patchJson('/api/v1/admin/applications/'.$application->id, [
        'public_config' => (object) ['hubStatus' => 'beta'],
    ])->assertOk();
    expect(Storage::disk('local')->exists($bgPath))->toBeFalse();
    $this->get('/api/v1/applications/flowt/images/background')->assertNotFound();

    // Poner icon_url a null mediante PATCH también elimina el icono local gestionado.
    $secondIcon = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => UploadedFile::fake()->image('icon2.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertOk();
    $secondIconPath = "applications/{$application->id}/icon-".applicationImageVersionFromUrl((string) $secondIcon->json('application.icon_url')).'.png';
    expect(Storage::disk('local')->exists($secondIconPath))->toBeTrue();

    $this->patchJson('/api/v1/admin/applications/'.$application->id, ['icon_url' => null])->assertOk();
    expect(Storage::disk('local')->exists($secondIconPath))->toBeFalse();
});

it('rechaza con 422 en español subir un fondo si public_config superaría 8 KB serializada y no guarda fichero', function () {
    $application = ApplicationFactory::new()->create([
        'key' => 'heavy-cfg',
        'public_config' => (object) ['text' => str_repeat('a', 8150)],
    ]);

    $response = $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => UploadedFile::fake()->image('bg.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('public_config');

    expect(implode(' ', $response->json('errors.public_config')))->toContain('8 KB')
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe([])
        ->and(AuditEntry::count())->toBe(0)
        ->and(property_exists($application->fresh()->public_config, 'backgroundImage'))->toBeFalse();
});

it('responde 404 si falla el stream al servir y usa local cuando filesystems.media_disk está vacío', function () {
    config(['filesystems.media_disk' => '']);
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);

    $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => UploadedFile::fake()->image('icon.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertOk();

    // Si el fichero desaparece entre findCurrent() y la apertura del stream, debe devolver 404 y nunca 500.
    // (El mock va antes del primer GET: la ruta conserva su instancia del controlador entre peticiones.)
    $this->partialMock(ApplicationImageStorage::class, function ($mock) use ($application): void {
        $mock->shouldReceive('findCurrent')->once()->andReturn("applications/{$application->id}/icon-missing-00000000.png");
    });

    $this->get('/api/v1/applications/flowt/images/icon')->assertNotFound()->assertJsonStructure(['message']);
});

it('recodifica PNG, JPEG y WebP eliminando metadatos y colas añadidas, conservando transparencia y calculando el hash sobre los bytes recodificados', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);

    // PNG con transparencia y datos añadidos al final.
    $gd = imagecreatetruecolor(16, 16);
    imagealphablending($gd, false);
    imagesavealpha($gd, true);
    imagefilledrectangle($gd, 0, 0, 15, 15, imagecolorallocatealpha($gd, 0, 0, 0, 127));
    imagesetpixel($gd, 8, 8, imagecolorallocatealpha($gd, 255, 0, 0, 0));

    ob_start();
    imagepng($gd);
    $rawPng = (string) ob_get_clean();
    $dirtyPng = $rawPng.'TRAILING_POLYGLOT_PAYLOAD';

    $pngPathTemp = tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($pngPathTemp, $dirtyPng);
    $pngUpload = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => new UploadedFile($pngPathTemp, 'transparent.png', null, null, true),
    ], ['Accept' => 'application/json'])->assertOk();

    $pngVersion = applicationImageVersionFromUrl((string) $pngUpload->json('application.icon_url'));
    $storedPng = (string) Storage::disk('local')->get("applications/{$application->id}/icon-{$pngVersion}.png");
    $decodedPng = imagecreatefromstring($storedPng);

    expect($storedPng)->not->toContain('TRAILING_POLYGLOT_PAYLOAD')
        ->and(explode('-', $pngVersion)[0])->toBe(substr(hash('sha256', $storedPng), 0, 8))
        ->and(explode('-', $pngVersion)[0])->not->toBe(substr(hash('sha256', $dirtyPng), 0, 8))
        ->and($decodedPng)->toBeInstanceOf(GdImage::class)
        ->and(imagecolorsforindex($decodedPng, imagecolorat($decodedPng, 0, 0))['alpha'])->toBe(127)
        ->and(imagecolorsforindex($decodedPng, imagecolorat($decodedPng, 8, 8))['alpha'])->toBe(0);

    // WebP con transparencia y cola añadida.
    ob_start();
    imagewebp($gd, null, 90);
    $rawWebp = (string) ob_get_clean();
    $dirtyWebp = $rawWebp.'WEBP_TRAILING_JUNK';

    $webpPathTemp = tempnam(sys_get_temp_dir(), 'webp');
    file_put_contents($webpPathTemp, $dirtyWebp);
    $webpUpload = $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => new UploadedFile($webpPathTemp, 'transparent.webp', null, null, true),
    ], ['Accept' => 'application/json'])->assertOk();

    $webpVersion = applicationImageVersionFromUrl((string) $webpUpload->json('application.public_config.backgroundImage'));
    $storedWebp = (string) Storage::disk('local')->get("applications/{$application->id}/background-{$webpVersion}.webp");
    $decodedWebp = imagecreatefromstring($storedWebp);

    expect($storedWebp)->not->toContain('WEBP_TRAILING_JUNK')
        ->and(explode('-', $webpVersion)[0])->toBe(substr(hash('sha256', $storedWebp), 0, 8))
        ->and($decodedWebp)->toBeInstanceOf(GdImage::class)
        ->and(imagecolorsforindex($decodedWebp, imagecolorat($decodedWebp, 0, 0))['alpha'])->toBeGreaterThanOrEqual(120)
        ->and(imagecolorsforindex($decodedWebp, imagecolorat($decodedWebp, 8, 8))['alpha'])->toBe(0);

    // JPEG con segmento de metadatos COM inyectado tras SOI.
    $jpegGd = imagecreatetruecolor(32, 32);
    ob_start();
    imagejpeg($jpegGd, null, 90);
    $rawJpeg = (string) ob_get_clean();
    $comment = 'EXIF_GPS_SECRET_PAYLOAD';
    $dirtyJpeg = substr($rawJpeg, 0, 2)."\xFF\xFE".pack('n', strlen($comment) + 2).$comment.substr($rawJpeg, 2);

    $jpegPathTemp = tempnam(sys_get_temp_dir(), 'jpg');
    file_put_contents($jpegPathTemp, $dirtyJpeg);
    $jpegUpload = $this->post('/api/v1/admin/applications/'.$application->id.'/images/background', [
        'image' => new UploadedFile($jpegPathTemp, 'photo.jpg', null, null, true),
    ], ['Accept' => 'application/json'])->assertOk();

    $jpegVersion = applicationImageVersionFromUrl((string) $jpegUpload->json('application.public_config.backgroundImage'));
    $storedJpeg = (string) Storage::disk('local')->get("applications/{$application->id}/background-{$jpegVersion}.jpg");

    expect($storedJpeg)->not->toContain('EXIF_GPS_SECRET_PAYLOAD')
        ->and(explode('-', $jpegVersion)[0])->toBe(substr(hash('sha256', $storedJpeg), 0, 8))
        ->and(explode('-', $jpegVersion)[0])->not->toBe(substr(hash('sha256', $dirtyJpeg), 0, 8));
});

it('redirige con 302 a la URL vigente si ?v= no coincide sin listar el disco y aplica throttle por IP', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt']);

    $upload = $this->post('/api/v1/admin/applications/'.$application->id.'/images/icon', [
        'image' => UploadedFile::fake()->image('icon.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertOk();
    $currentUrl = (string) $upload->json('application.icon_url');

    Auth::guard('web')->logout();
    Auth::forgetGuards();
    $this->flushSession();

    // Un ?v= obsoleto o arbitrario redirige 302 a la URL vigente.
    $mismatch = $this->get('/api/v1/applications/flowt/images/icon?v=obsoleta-00000000')
        ->assertStatus(302)
        ->assertHeader('Location', $currentUrl);
    expect($mismatch->headers->getCookies())->toBe([])
        ->and($mismatch->headers->has('Set-Cookie'))->toBeFalse();

    $this->get('/api/v1/applications/flowt/images/icon?v=')
        ->assertStatus(302)
        ->assertHeader('Location', $currentUrl);

    // Límite de peticiones (120/min por IP) y 429.
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.80'])
        ->get('/api/v1/applications/flowt/images/icon')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '120');

    RateLimiter::for('public-media', fn (Request $request) => Limit::perMinute(2)->by($request->ip()));

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.81'])->get('/api/v1/applications/flowt/images/icon')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.81'])->get('/api/v1/applications/flowt/images/icon')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.81'])->get('/api/v1/applications/flowt/images/icon')->assertTooManyRequests();

    // Otra IP no queda bloqueada por el límite de la primera.
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.82'])->get('/api/v1/applications/flowt/images/icon')->assertOk();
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

it('registra un warning si el disco falla al eliminar ficheros o el directorio de imágenes', function () {
    Log::spy();

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->once()->with(['applications/test/icon-11111111-22222222.png'])->andReturn(false);
    $disk->shouldReceive('deleteDirectory')->once()->with('applications/test')->andReturn(false);
    Storage::shouldReceive('disk')->twice()->with('local')->andReturn($disk);

    $storage = app(ApplicationImageStorage::class);
    $storage->delete(['applications/test/icon-11111111-22222222.png']);
    $storage->deleteDirectory('test');

    Log::shouldHaveReceived('warning')->twice();
});

it('borra el directorio de imágenes al eliminar la aplicación tras confirmar la transacción', function () {
    $application = ApplicationFactory::new()->create(['key' => 'delete-images-app']);
    $path = "applications/{$application->id}/icon-11111111-22222222.png";
    Storage::disk('local')->put($path, 'bytes');

    try {
        DB::transaction(function () use ($application): void {
            $application->delete();
            throw new RuntimeException('Rollback simulado.');
        });
    } catch (RuntimeException) {
    }

    expect(Application::query()->find($application->id))->not->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeTrue();

    $fresh = Application::query()->findOrFail($application->id);
    DB::transaction(function () use ($fresh, $path): void {
        $fresh->delete();
        expect(Storage::disk('local')->exists($path))->toBeTrue();
    });

    expect(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(Storage::disk('local')->files("applications/{$application->id}"))->toBe([]);
});
