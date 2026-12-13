<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Las horas que teclea una persona se guardan como las marca el reloj de la planta, pero la
 * aplicación las manda como momento exacto en UTC: aquí se devuelven a la hora de la planta.
 */
trait ReadsPlantClock
{
    /** @return list<string> */
    abstract protected function plantClockFields(): array;

    protected function prepareForValidation(): void
    {
        $input = $this->all();

        foreach (Arr::dot($input) as $key => $value) {
            if (Str::is($this->plantClockFields(), $key)) {
                Arr::set($input, $key, plant_typed($value));
            }
        }

        $this->merge($input);
    }
}
