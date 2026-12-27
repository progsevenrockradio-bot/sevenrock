<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiProviderConnection extends Model
{
    protected $fillable = ['provider', 'api_key', 'free_plan_confirmed'];
    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return ['api_key' => 'encrypted', 'free_plan_confirmed' => 'boolean'];
    }
}
