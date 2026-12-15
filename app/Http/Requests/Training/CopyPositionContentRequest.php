<?php

namespace App\Http\Requests\Training;

use App\Enums\Position;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class CopyPositionContentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from' => ['required', new Enum(Position::class)],
            'to' => ['required', new Enum(Position::class), 'different:from'],
        ];
    }

    public function from(): Position
    {
        return Position::from($this->validated('from'));
    }

    public function to(): Position
    {
        return Position::from($this->validated('to'));
    }
}
