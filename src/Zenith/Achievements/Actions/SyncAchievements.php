<?php

namespace Zenith\Achievements\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Achievements\Models\Achievement;

/** Guarda los niveles alcanzados que aún no constaban, con el día en que se alcanzaron según el historial. */
class SyncAchievements
{
    public function __construct(private GetAchievements $get) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, mixed>} */
    public function execute(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            // Serializa también los primeros niveles, aún inexistentes, y las ediciones del historial.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $result = $this->get->execute($user->id);
            $newly = [];
            foreach ($result['data'] as &$item) {
                $existing = array_column($item['unlocked'], 'level');
                for ($level = 1; $level <= $item['level']; $level++) {
                    if (in_array($level, $existing, true)) {
                        continue;
                    }
                    $threshold = $item['thresholds'][$level - 1];
                    $reachedOn = $item['level_dates'][$level - 1] ?? null;
                    $achievement = new Achievement;
                    $achievement->user_id = $user->id;
                    $achievement->achievement_code = $item['code'];
                    $achievement->level = $level;
                    $achievement->context = ['threshold' => $threshold, 'reached_on' => $reachedOn];
                    $achievement->achieved_at = now()->startOfSecond();
                    $achievement->save();
                    $item['unlocked'][] = ['level' => $level, 'achieved_at' => $achievement->achieved_at->toISOString()];
                    $newly[] = ['code' => $item['code'], 'level' => $level, 'threshold' => $threshold, 'reached_on' => $reachedOn];
                }
                usort($item['unlocked'], static fn (array $left, array $right) => $left['level'] <=> $right['level']);
            }
            unset($item);
            $result['meta']['newly_unlocked'] = $newly;

            return $result;
        });
    }
}
