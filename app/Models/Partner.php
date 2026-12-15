<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
    protected $fillable = [
        'name',
        'key_prefix',
        'key_hash',
        'allowed_roles',
        'allowed_ips',
        'sandbox_only',
        'is_active',
        'last_used_at',
    ];

    protected $casts = [
        'allowed_roles' => 'array',
        'allowed_ips'   => 'array',
        'sandbox_only'  => 'boolean',
        'is_active'     => 'boolean',
        'last_used_at'  => 'datetime',
    ];

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    public static function findByKey(string $key): ?self
    {
        return self::where('key_hash', self::hashKey($key))->where('is_active', true)->first();
    }
}
