<?php

namespace Modules\LiveTV\Models;

use App\Models\BaseModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class LiveTV extends BaseModel
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'livetvs';
    protected $fillable=['name'];
    const CUSTOM_FIELD_MODEL = 'Modules\LiveTV\Models\LiveTV';

    /**
     * Create a new factory instance for the model.
     *
     * @return \Illuminate\Database\Eloquent\Factories\Factory
     */


    protected $appends = ['feature_image'];

    protected function getFeatureImageAttribute()
    {
        $media = $this->getFirstMediaUrl('feature_image');
        return isset($media) && ! empty($media) ? $media : null;
    }
    protected static function newFactory()
    {
        return \Modules\LiveTV\database\factories\LiveTVFactory::new();
    }
}
