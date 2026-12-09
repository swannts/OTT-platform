<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentSuitabilityCriterion extends Model
{
    protected $table = 'content_suitability_criteria';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['id'];

    protected $casts = ['enabled' => 'boolean'];
}
