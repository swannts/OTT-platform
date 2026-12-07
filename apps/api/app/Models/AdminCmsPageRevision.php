<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\Page\Models\Page;

class AdminCmsPageRevision extends Model
{
    protected $table = 'admin_cms_page_revisions';

    protected $guarded = ['id'];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['page_id', 'page', 'submitted_by', 'reviewed_by'];

    protected $appends = ['page_slug'];

    protected $casts = [
        'submitted_at' => 'immutable_datetime',
        'reviewed_at' => 'immutable_datetime',
    ];

    public function page()
    {
        return $this->belongsTo(Page::class, 'page_id');
    }

    public function getPageSlugAttribute(): ?string
    {
        return $this->page?->slug;
    }

    protected static function booted(): void
    {
        static::creating(function (self $revision): void {
            if (! $revision->getKey()) $revision->setAttribute($revision->getKeyName(), (string) Str::uuid7());
        });
    }
}
