<?php

namespace App\Http\Requests\API;

use Illuminate\Foundation\Http\FormRequest;

abstract class ApiFormRequest extends FormRequest
{
    public function expectsJson(): bool
    {
        return true;
    }
}
