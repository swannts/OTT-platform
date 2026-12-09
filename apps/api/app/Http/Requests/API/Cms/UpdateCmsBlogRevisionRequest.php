<?php

namespace App\Http\Requests\API\Cms;

use Illuminate\Support\Facades\DB;

class UpdateCmsBlogRevisionRequest extends BaseCmsBlogRevisionRequest
{
    protected function isCreating(): bool
    {
        return false;
    }

    protected function currentBlogId(): ?int
    {
        $revision = (string) $this->route('revision');
        $current = DB::table('admin_cms_blog_revisions')->where('id', $revision)->first();
        abort_unless($current, 404);

        return $current->blog_id === null ? null : (int) $current->blog_id;
    }
}
