<?php

namespace App\Http\Requests\API\Cms;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Mews\Purifier\Facades\Purifier;

abstract class BaseCmsBlogRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    abstract protected function isCreating(): bool;

    abstract protected function currentBlogId(): ?int;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isCreating();
        $currentBlogId = $this->currentBlogId();

        $slugRule = Rule::unique('blogs', 'slug');
        if ($currentBlogId !== null) {
            $slugRule->ignore($currentBlogId);
        }

        return [
            ...($creating ? [
                'operation' => ['required', Rule::in(['create', 'update'])],
                'blog_slug' => ['nullable', 'string', 'max:255', Rule::exists('blogs', 'slug')->whereNull('deleted_at')],
            ] : []),
            'title' => ['required', 'string', 'max:255'],
            'title_bn' => ['nullable', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', $slugRule],
            'summary' => ['nullable', 'string', 'max:10000'],
            'summary_bn' => ['nullable', 'string', 'max:10000'],
            'content' => ['required', 'string', 'max:1000000'],
            'content_bn' => ['nullable', 'string', 'max:1000000'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_title_bn' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'seo_description_bn' => ['nullable', 'string', 'max:500'],
            'image_url' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:128'],
            'category_bn' => ['nullable', 'string', 'max:128'],
            'tags' => ['sometimes', 'array', 'max:30'],
            'tags.*' => ['string', 'max:64', 'distinct'],
            'tags_bn' => ['sometimes', 'array', 'max:30'],
            'tags_bn.*' => ['string', 'max:64', 'distinct'],
            'author_name' => ['required', 'string', 'max:191'],
            'author_avatar' => ['nullable', 'string', 'max:255'],
            'reading_time' => ['required', 'integer', 'min:1', 'max:600'],
            'is_featured' => ['sometimes', 'boolean'],
            'publish_status' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    public function sanitizedPayload(): array
    {
        $data = $this->validated();

        foreach (['title', 'title_bn', 'slug', 'category', 'category_bn', 'author_name', 'reason', 'seo_title', 'seo_title_bn'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        foreach (['seo_title', 'seo_title_bn', 'seo_description', 'seo_description_bn'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim(strip_tags($data[$field]));
            }
        }
        abort_if(mb_strlen($data['title']) < 2 || mb_strlen($data['reason']) < 5, 422, 'Title and reason must contain meaningful text.');
        if ($this->isCreating()) {
            abort_if(($data['operation'] === 'create') !== empty($data['blog_slug']), 422, 'Create revisions cannot reference a blog; update revisions must reference one.');
        }

        $data['content'] = Purifier::clean($data['content']);
        $data['content_bn'] = isset($data['content_bn']) ? Purifier::clean($data['content_bn']) : null;
        $data['publish_status'] = (bool) $data['publish_status'];
        $data['is_featured'] = (bool) ($data['is_featured'] ?? false);
        $data['category'] = trim((string) ($data['category'] ?? '')) ?: 'General';

        foreach (['image_url', 'author_avatar'] as $field) {
            if (! empty($data[$field])) {
                $scheme = parse_url($data[$field], PHP_URL_SCHEME);
                abort_if(
                    ($scheme !== null && ! in_array(strtolower($scheme), ['http', 'https'], true))
                    || ($scheme === null && (! str_starts_with($data[$field], '/') || str_starts_with($data[$field], '//'))),
                    422,
                    'Artwork must use an HTTP(S) URL or an application-relative path.',
                );
            }
        }

        $data['tags'] = array_values(array_unique(array_map('trim', $data['tags'] ?? [])));
        $data['tags_bn'] = array_values(array_unique(array_map('trim', $data['tags_bn'] ?? [])));
        abort_if(! $data['tags'] && array_key_exists('tags', $this->all()) && $this->input('tags') !== [], 422, 'Tags cannot contain blank entries only.');

        return $data;
    }
}
