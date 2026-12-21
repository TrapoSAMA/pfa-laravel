<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Foundation\Auth\User;
use Laravel\Sanctum\HasApiTokens;

final class ApiAdmin extends User
{
    use HasApiTokens;

    protected $connection = 'pfa_api';

    protected $primaryKey = 'username';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $visible = ['username'];

    public function getTable(): string
    {
        return trim(table_by_key('admin'), chr(96));
    }
}
