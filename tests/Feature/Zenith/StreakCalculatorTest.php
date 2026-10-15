<?php

use Zenith\Streak\Actions\StreakCalculator;

it('calcula rachas a partir de fechas con una tabla de reglas semanales', function (array $trained, array $protected, int $goal, string $today, array $expected) {
    $result = (new StreakCalculator)->calculate($trained, $protected, static fn (string $weekStart): int => $goal, $today);
    foreach ($expected as $key => $value) {
        $actual = array_key_exists($key, $result) ? $result[$key] : $result['current_week'][$key];
        expect($actual)->toBe($value);
    }
    expect($result['current_week']['days'])->toHaveCount(7)
        ->and($result['current_week']['days'][0]['date'])->toBe($result['current_week']['week_start']);
})->with([
    'sin historial, racha viva el martes' => [[], [], 4, '2026-10-13', ['current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 0, 'alive' => true, 'needed' => 4, 'remaining_days' => 6, 'completed' => false]],
    'sin historial, racha rota el domingo' => [[], [], 4, '2026-10-18', ['current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 0, 'alive' => false, 'remaining_days' => 1]],
    'dos días entrenados distintos, racha viva' => [['2026-10-12', '2026-10-13', '2026-10-13'], [], 4, '2026-10-13', ['training_days' => 2, 'current_days' => 2, 'needed' => 2, 'remaining_days' => 5, 'alive' => true]],
    'objetivo ya cumplido' => [['2026-10-12', '2026-10-13', '2026-10-14'], [], 3, '2026-10-14', ['current_days' => 3, 'current_weeks' => 1, 'best_weeks' => 1, 'completed' => true, 'bridge' => false, 'needed' => 0]],
    'el justificante rebaja el objetivo' => [['2026-10-12'], ['2026-10-13'], 4, '2026-10-13', ['effective_target' => 3, 'protected_days' => 1, 'training_days' => 1, 'needed' => 2, 'remaining_days' => 5, 'alive' => true]],
    'cumplido con justificante' => [['2026-10-12'], ['2026-10-13'], 2, '2026-10-13', ['current_days' => 1, 'current_weeks' => 1, 'best_weeks' => 1, 'completed' => true, 'bridge' => false]],
    'el entrenamiento prevalece en un día justificado' => [['2026-10-12'], ['2026-10-12'], 4, '2026-10-13', ['protected_days' => 0, 'training_days' => 1, 'effective_target' => 4, 'current_days' => 1]],
    'fechas futuras ignoradas' => [['2026-10-12', '2026-10-14'], ['2026-10-15', '2027-10-15'], 4, '2026-10-13', ['training_days' => 1, 'protected_days' => 0, 'effective_target' => 4, 'current_days' => 1]],
    'solo fechas futuras' => [['2027-10-12'], ['2027-10-13'], 4, '2026-10-13', ['current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 0]],
    'la semana puente anterior conserva la racha' => [['2026-09-28', '2026-09-29', '2026-10-12'], ['2026-10-05', '2026-10-06'], 2, '2026-10-13', ['current_days' => 3, 'current_weeks' => 1, 'best_weeks' => 1, 'alive' => true]],
    'la semana puente actual conserva la anterior sin incrementar' => [['2026-10-05', '2026-10-06'], ['2026-10-12', '2026-10-13'], 2, '2026-10-13', ['current_days' => 2, 'current_weeks' => 1, 'best_weeks' => 1, 'bridge' => true, 'completed' => true, 'effective_target' => 0]],
    'las semanas puente no incrementan la racha' => [[], ['2026-10-05', '2026-10-06', '2026-10-12', '2026-10-13'], 2, '2026-10-13', ['current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 0, 'bridge' => true]],
    'la semana actual rota conserva la mejor racha' => [['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08', '2026-10-12'], [], 4, '2026-10-18', ['alive' => false, 'current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 1]],
    'una semana incompleta rompe la cadena anterior' => [['2026-09-14', '2026-09-15', '2026-09-21', '2026-09-22', '2026-10-05', '2026-10-06', '2026-10-12'], [], 2, '2026-10-13', ['current_days' => 3, 'current_weeks' => 1, 'best_weeks' => 2]],
    'el cambio de año conserva la semana del lunes' => [['2025-12-22', '2025-12-23', '2025-12-29', '2025-12-30'], [], 2, '2026-01-01', ['week_start' => '2025-12-29', 'current_days' => 4, 'current_weeks' => 2, 'best_weeks' => 2, 'remaining_days' => 4]],
    'objetivo cero permite una semana puente' => [[], [], 0, '2026-10-18', ['weekly_goal' => 0, 'effective_target' => 0, 'needed' => 0, 'alive' => true, 'bridge' => true, 'completed' => true]],
    'entrenar hoy domingo deja cero días disponibles' => [['2026-10-18'], [], 2, '2026-10-18', ['remaining_days' => 0, 'needed' => 1, 'alive' => false, 'current_days' => 0]],
    'hoy sigue disponible si no se ha utilizado' => [['2026-10-12'], [], 2, '2026-10-18', ['remaining_days' => 1, 'needed' => 1, 'alive' => true, 'current_days' => 1]],
]);

it('marca días futuros sin entrenamientos ni justificantes y resuelve solapamientos en el detalle diario', function () {
    $result = (new StreakCalculator)->calculate(['2026-10-12', '2026-10-14'], ['2026-10-12', '2026-10-13', '2026-10-14'], static fn (string $weekStart): int => 4, '2026-10-13');
    expect($result['current_week']['days'][0])->toEqual(['date' => '2026-10-12', 'trained' => true, 'protected' => false, 'future' => false])
        ->and($result['current_week']['days'][1])->toEqual(['date' => '2026-10-13', 'trained' => false, 'protected' => true, 'future' => false])
        ->and($result['current_week']['days'][2])->toEqual(['date' => '2026-10-14', 'trained' => false, 'protected' => false, 'future' => true]);
});

it('evalúa cada semana con su objetivo y una semana vacía conserva la cadena sin incrementarla', function () {
    $goals = ['2026-09-28' => 1, '2026-10-05' => 0, '2026-10-12' => 3];
    $result = (new StreakCalculator)->calculate(['2026-09-28', '2026-10-12', '2026-10-13', '2026-10-14'], [],
        static fn (string $weekStart): int => $goals[$weekStart], '2026-10-14');
    expect($result)->toMatchArray(['weekly_goal' => 3, 'current_days' => 4, 'current_weeks' => 2, 'best_weeks' => 2]);
});
