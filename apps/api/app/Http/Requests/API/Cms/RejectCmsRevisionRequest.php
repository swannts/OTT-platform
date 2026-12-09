<?php

namespace App\Http\Requests\API\Cms;

use Illuminate\Foundation\Http\FormRequest;

class RejectCmsRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'review_note' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    public function trimmedNote(): string
    {
        $note = trim((string) $this->validated('review_note'));
        abort_if(mb_strlen($note) < 5, 422, 'Reviewer feedback must contain at least five non-space characters.');

        return $note;
    }
}
