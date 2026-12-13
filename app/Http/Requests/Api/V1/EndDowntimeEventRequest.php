<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsPlantClock;
use Illuminate\Foundation\Http\FormRequest;

class EndDowntimeEventRequest extends FormRequest
{
    use ReadsPlantClock;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Absent means "right now" — the usual case when the operator closes
            // the paro from the floor as the line restarts.
            'ended_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /** @return list<string> */
    protected function plantClockFields(): array
    {
        return ['ended_at'];
    }
}
