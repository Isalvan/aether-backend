<?php

namespace Zenith\Achievements\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Achievements\Models\Achievement;

class SyncAchievements
{
    public function __construct(private GetAchievements $get) {}

    /** @return array<string, mixed> */
    public function execute(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            // Serializa también los primeros niveles, aún inexistentes, y las ediciones del historial.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $data = $this->get->execute($user->id);
            $newly = [];
            foreach ($data as &$item) {
                $existing = array_column($item['unlocked'], 'level');
                for ($level = 1; $level <= $item['level']; $level++) {
                    if (in_array($level, $existing, true)) {
                        continue;
                    }
                    $tier = $item['tiers'][$level - 1];
                    $achievement = new Achievement;
                    $achievement->user_id = $user->id;
                    $achievement->achievement_code = $item['code'];
                    $achievement->level = $level;
                    $achievement->context = ['tier' => $tier];
                    $achievement->achieved_at = now()->startOfSecond();
                    $achievement->save();
                    $item['unlocked'][] = ['level' => $level, 'tier' => $tier, 'achieved_at' => $achievement->achieved_at->toISOString()];
                    $newly[] = ['code' => $item['code'], 'level' => $level, 'tier' => $tier];
                }
                usort($item['unlocked'], static fn (array $left, array $right) => $left['level'] <=> $right['level']);
            }
            unset($item);

            return ['data' => $data, 'meta' => ['newly_unlocked' => $newly]];
        });
    }
}
