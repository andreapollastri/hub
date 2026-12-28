<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A value that belongs to the whole server and is edited in the browser.
 */
class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function read(string $key): array
    {
        return self::find($key)?->value ?? [];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function write(string $key, array $value): void
    {
        self::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
