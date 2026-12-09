<?php

namespace App\Http\Requests\API\Cms;

use Illuminate\Support\Facades\DB;

class StoreCmsBlogRevisionRequest extends BaseCmsBlogRevisionRequest
{
    protected function isCreating(): bool
    {
        return true;
    }

    protected function currentBlogId(): ?int
    {
        if ($this->input('operation') !== 'update') {
            return null;
        }

        $id = DB::table('blogs')->where('slug', $this->input('blog_slug'))->whereNull('deleted_at')->value('id');

        return $id === null ? null : (int) $id;
    }
}
