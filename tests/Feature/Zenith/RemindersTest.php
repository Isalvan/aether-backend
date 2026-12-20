<?php

use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Identity\Models\User;
use Platform\Notifications\Models\Notification;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Reminders\Actions\SendTrainingReminder;
use Zenith\Settings\Models\UserSettings;

require_once __DIR__.'/ComplianceFixtures.php';

uses(RefreshDatabase::class);

/** @param list<int>|null $days */
function reminderSettings(User $user, ?string $time = '19:00', ?array $days = null, bool $enabled = true): UserSettings
{
    $settings = new UserSettings(['internal_reminders_enabled' => $enabled, 'reminder_time' => $time, 'reminder_days' => $days]);
    $settings->user_id = $user->id;
    $settings->save();

    return $settings;
}

it('avisa una sola vez cuando cada día que queda hace falta para cumplir la semana', function () {
    $user = zenithUser();
    complianceGoal($user, 3);
    // Viernes: quedan jueves (vence el viernes), viernes, sábado y domingo; hay margen.
    $this->travelTo(CarbonImmutable::parse('2026-10-23T12:00:00Z'));
    app(EvaluateWeek::class)->execute($user->id, '2026-10-19');
    expect(Notification::query()->where('type', 'zenith.compliance.at_risk')->count())->toBe(0);
    // Sábado: quedan viernes, sábado y domingo, y faltan tres entrenamientos.
    $this->travelTo(CarbonImmutable::parse('2026-10-24T12:00:00Z'));
    $state = app(EvaluateWeek::class)->execute($user->id, '2026-10-19');
    app(EvaluateWeek::class)->execute($user->id, '2026-10-19');
    $notifications = Notification::query()->where('type', 'zenith.compliance.at_risk')->get();
    expect($state->status)->toBe('in_progress')->and($state->at_risk_notified_at)->not->toBeNull()
        ->and($notifications)->toHaveCount(1)
        ->and($notifications->first()->user_id)->toBe($user->id)
        ->and($notifications->first()->context)->toMatchArray(['week_start' => '2026-10-19', 'needed' => 3]);
});

it('no avisa de una semana ya cumplida, declarada incumplida o cerrada', function () {
    $user = zenithUser();
    complianceGoal($user, 1);
    $this->travelTo(CarbonImmutable::parse('2026-10-25T12:00:00Z'));
    complianceWorkout($user, '2026-10-20');
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->status)->toBe('met');
    $other = zenithUser();
    complianceGoal($other, 5);
    expect(app(EvaluateWeek::class)->execute($other->id, '2026-10-19')->status)->toBe('shortfall')
        ->and(app(EvaluateWeek::class)->execute($other->id, '2026-10-12')->status)->toBe('shortfall')
        ->and(Notification::query()->where('type', 'zenith.compliance.at_risk')->count())->toBe(0);
});

it('envía el recordatorio a la hora local una vez al día y solo si no se ha entrenado', function () {
    $user = zenithUser();
    reminderSettings($user);
    $send = app(SendTrainingReminder::class);
    // 17:10 UTC son las 18:10 en Madrid (horario de invierno): todavía no toca.
    expect($send->execute($user->id, CarbonImmutable::parse('2026-11-02T17:10:00Z')))->toBeFalse()
        ->and($send->execute($user->id, CarbonImmutable::parse('2026-11-02T18:10:00Z')))->toBeTrue()
        ->and($send->execute($user->id, CarbonImmutable::parse('2026-11-02T18:25:00Z')))->toBeFalse();
    complianceWorkout($user, '2026-11-03');
    expect($send->execute($user->id, CarbonImmutable::parse('2026-11-03T18:10:00Z')))->toBeFalse()
        // Fuera del margen de dos horas no se envía con retraso.
        ->and($send->execute($user->id, CarbonImmutable::parse('2026-11-04T20:05:00Z')))->toBeFalse()
        ->and(Notification::query()->where('user_id', $user->id)->where('type', 'zenith.training_reminder')->count())->toBe(1);
});

it('respeta los días elegidos, la desactivación y la hora vacía', function () {
    $monday = zenithUser();
    reminderSettings($monday, days: [1]);
    $off = zenithUser();
    reminderSettings($off, enabled: false);
    $noTime = zenithUser();
    reminderSettings($noTime, time: null);
    $none = zenithUser();
    reminderSettings($none, days: []);
    $send = app(SendTrainingReminder::class);
    $tuesday = CarbonImmutable::parse('2026-11-03T18:10:00Z');
    expect($send->execute($monday->id, $tuesday))->toBeFalse()
        ->and($send->execute($monday->id, CarbonImmutable::parse('2026-11-02T18:10:00Z')))->toBeTrue()
        ->and($send->execute($off->id, $tuesday))->toBeFalse()
        ->and($send->execute($noTime->id, $tuesday))->toBeFalse()
        ->and($send->execute($none->id, $tuesday))->toBeFalse();
});

it('el comando solo recuerda a cuentas activas con acceso a Zenith', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02T18:10:00Z'));
    $user = zenithUser();
    reminderSettings($user);
    $withoutAccess = UserFactory::new()->create();
    reminderSettings($withoutAccess);
    $this->artisan('zenith:reminders:send')->expectsOutput('Recordatorios enviados: 1.')->assertSuccessful();
    $this->artisan('zenith:reminders:send')->expectsOutput('Recordatorios enviados: 0.')->assertSuccessful();
    expect(Notification::query()->where('type', 'zenith.training_reminder')->pluck('user_id')->all())->toBe([$user->id]);
});

it('envía a medianoche el recordatorio de las 23:58 si no se entrenó en la fecha programada', function () {
    $user = zenithUser();
    $settings = reminderSettings($user, '23:58', [1]);
    $trained = zenithUser();
    reminderSettings($trained, '23:58', [1]);
    complianceWorkout($trained, '2026-11-02');

    // El lunes a las 23:00 UTC ya es martes a las 00:00 en Madrid.
    $this->travelTo(CarbonImmutable::parse('2026-11-02T23:00:00Z'));
    $this->artisan('zenith:reminders:send')->expectsOutput('Recordatorios enviados: 1.')->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-11-02T23:15:00Z'));
    $this->artisan('zenith:reminders:send')->expectsOutput('Recordatorios enviados: 0.')->assertSuccessful();

    $notification = Notification::query()->where('type', 'zenith.training_reminder')->sole();
    expect($notification->user_id)->toBe($user->id)
        ->and($notification->context)->toMatchArray(['date' => '2026-11-02'])
        ->and($settings->refresh()->getAttribute('last_reminder_on'))->toBe('2026-11-02');
});

it('no expone la marca interna del último recordatorio en los ajustes', function () {
    $user = zenithUser();
    reminderSettings($user);
    app(SendTrainingReminder::class)->execute($user->id, CarbonImmutable::parse('2026-11-02T18:10:00Z'));
    expect(UserSettings::query()->findOrFail($user->id)->payload())->not->toHaveKey('last_reminder_on');
});
