<?php

namespace Zenith\Creatine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Un día en el que se tomó la creatina. Los días sin fila son los que no se tomó.
 *
 * @property string $id
 * @property string $user_id
 * @property Carbon $day
 * @property string|null $taken_time
 */
class CreatineIntake extends Model
{
    use HasUuidV7;

    protected $table = 'zenith_creatine_intakes';

    protected $fillable = ['taken_time'];

    protected function casts(): array
    {
        return ['day' => 'date'];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'date' => $this->day->toDateString(),
            'time' => $this->taken_time === null ? null : substr($this->taken_time, 0, 5),
        ];
    }
}
