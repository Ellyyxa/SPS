<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'student_id',
    'name',
    'email',
    'programme',
    'course',
    'semester',
    'profile_photo_path',
    'password',
    'role'
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ACCOUNT_ACTIVE = 'active';

    public const ACCOUNT_PENDING = 'pending_activation';

    public function hasActiveAccount(): bool
    {
        return $this->account_status === self::ACCOUNT_ACTIVE;
    }

    public function isPendingStudent(): bool
    {
        return $this->role === 'student' && $this->account_status === self::ACCOUNT_PENDING;
    }

    protected $attributes = [
        'account_status' => self::ACCOUNT_ACTIVE,
        'evening_emotion_reminder' => false,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'evening_emotion_reminder' => 'boolean',
        ];
    }

    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    public function moods()
    {
        return $this->hasMany(Mood::class);
    }

    public function supportStaffAuthorization(): HasOne
    {
        return $this->hasOne(SupportStaffAuthorization::class);
    }

    public function sentNotifications()
    {
        return $this->hasMany(Notification::class, 'admin_id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class, 'user_id');
    }

    // Gamification
    public function gamificationProfile()
    {
        return $this->hasOne(GamificationProfile::class);
    }

    public function xpTransactions()
    {
        return $this->hasMany(XpTransaction::class);
    }

    public function achievements()
    {
        return $this->hasMany(UserAchievement::class);
    }
}
