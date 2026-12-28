<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PackageFinding extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['rule', 'severity', 'title', 'file', 'line', 'excerpt'];
}
