<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PackageAdvisory extends Model
{
    protected $fillable = ['key', 'title', 'link', 'cve', 'severity', 'affected', 'reported_at'];

    protected function casts(): array
    {
        return ['reported_at' => 'datetime'];
    }
}
