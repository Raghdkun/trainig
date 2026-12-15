<?php

namespace App\Http\Requests\Training;

use App\Concerns\TrainingValidationRules;
use App\Enums\Position;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class SectionRequest extends FormRequest
{
    use TrainingValidationRules;

    /**
     * A station belongs to one position's content, chosen when it's created.
     * Editing never takes a position, so a station can't be moved into
     * another position's curriculum.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->isMethod('POST')
            ? [...$this->sectionRules(), 'position' => ['required', new Enum(Position::class)]]
            : $this->sectionRules();
    }
}
