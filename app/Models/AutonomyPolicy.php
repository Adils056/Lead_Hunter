<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class AutonomyPolicy extends Model
{
    use BelongsToTenant;
    protected $table = 'autonomy_policies';

    protected $fillable = ['action','mode','limits','updated_by'];

    protected function casts(): array
    {
        return ['limits' => 'array'];
    }
}
