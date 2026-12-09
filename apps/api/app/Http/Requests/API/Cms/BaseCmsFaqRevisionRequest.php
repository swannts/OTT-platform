<?php

namespace App\Http\Requests\API\Cms;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Mews\Purifier\Facades\Purifier;

abstract class BaseCmsFaqRevisionRequest extends FormRequest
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
                'operation' => ['required', Rule::in(['create', 'update'])],
                'faq_public_id' => ['nullable', 'uuid', Rule::exists('faqs', 'public_id')->whereNull('deleted_at')],
            ] : []),
            'question' => ['required', 'string', 'max:255'],
            'question_bn' => ['nullable', 'string', 'max:255'],
            'answer' => ['required', 'string', 'max:100000'],
            'answer_bn' => ['nullable', 'string', 'max:100000'],
            'publish_status' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    public function sanitizedPayload(): array
    {
        $data = $this->validated();

        foreach (['question', 'question_bn', 'reason'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        abort_if(mb_strlen($data['question']) < 2 || mb_strlen($data['reason']) < 5, 422, 'Question and reason must contain meaningful text.');
        $data['answer'] = Purifier::clean($data['answer']);
        $data['answer_bn'] = isset($data['answer_bn']) ? Purifier::clean($data['answer_bn']) : null;
        $data['publish_status'] = (bool) $data['publish_status'];

        return $data;
    }
}
