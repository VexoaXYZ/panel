<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $mailer
 * @property string $error
 * @property Carbon $created_at
 */
class MailFailure extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['mailer', 'error'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
