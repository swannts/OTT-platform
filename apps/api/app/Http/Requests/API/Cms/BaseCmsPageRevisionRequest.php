<?php

namespace App\Http\Requests\API\Cms;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Mews\Purifier\Facades\Purifier;

abstract class BaseCmsPageRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    abstract protected function isCreating(): bool;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...($this->isCreating() ? [
                'page_slug' => ['nullable', 'string', 'max:191', 'exists:pages,slug'],
                'operation' => ['required', Rule::in(['create', 'update'])],
            ] : []),
            'slug' => ['required', 'string', 'max:191', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'name' => ['required', 'string', 'max:255'],
            'name_bn' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:200000'],
            'description_bn' => ['nullable', 'string', 'max:200000'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    public function sanitizedPayload(): array
    {
        $data = $this->validated();

        $data['name'] = trim($data['name']);
        $data['name_bn'] = isset($data['name_bn']) ? trim($data['name_bn']) : null;
        $data['reason'] = trim($data['reason']);
        $data['description'] = Purifier::clean($data['description']);
        $data['description_bn'] = isset($data['description_bn']) ? Purifier::clean($data['description_bn']) : null;

        $errors = [];
        if (mb_strlen($data['name']) < 2) {
            $errors['name'] = 'The English page title must contain at least two non-space characters.';
        }
        if ($data['name_bn'] === '') {
            $data['name_bn'] = null;
        }
        if (mb_strlen($data['reason']) < 5) {
            $errors['reason'] = 'The change reason must contain at least five non-space characters.';
        }
        if (trim($data['description']) === '') {
            $errors['description'] = 'The English page content is empty after sanitization.';
        }
        if ($data['description_bn'] !== null && trim($data['description_bn']) === '') {
            $data['description_bn'] = null;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }
}
