<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'visible'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    public function isHiddenFromInterface(): bool
    {
        return in_array(mb_strtolower($this->email), self::hiddenEmails(), true);
    }

    /** @return list<string> */
    public static function hiddenEmails(): array
    {
        return array_values(array_unique(array_filter([
            'sa',
            mb_strtolower(trim((string) config('smartgate.hidden_admin_email', 'amacias@requinsoft.com'))),
        ])));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'visible' => 'boolean',
        ];
    }
}
