<?php

namespace App\Models;

use App\Services\ProfilePhotoStorage;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'plain_password',
        'role',
        'status',
        'first_name',
        'last_name',
        'phone',
        'country_code',
        'dob',
        'address',
        'city',
        'country',
        'pincode',
        'family_members',
        'nationality',
        'insurance',
        'marital_status',
        'desired_job',
        'notes',
        'service',
        'consultant',
        'total_files',
        'files_modified',
        'last_login_at',
        'email_verified_at',
        'profile_photo_path',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $appends = [
        'is_verified',
        'profile_photo_url',
    ];

    public function getIsVerifiedAttribute(): bool
    {
        return !is_null($this->email_verified_at);
    }

    public function getProfilePhotoUrlAttribute(): ?string
    {
        if (!$this->profile_photo_path) {
            return null;
        }

        if (app(ProfilePhotoStorage::class)->isVercelBlobUrl($this->profile_photo_path)) {
            return $this->profile_photo_path;
        }

        if (!Storage::disk('public')->exists($this->profile_photo_path)) {
            return null;
        }

        return route('api.v1.profile-photos.show', [
            'id' => $this->getKey(),
            'v' => sha1($this->profile_photo_path),
        ]);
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
            'family_members' => 'integer',
            'total_files' => 'integer',
            'files_modified' => 'integer',
            'last_login_at' => 'datetime',
        ];
    }

    public function todos(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Todo::class);
    }

    public function assignedTodos(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Todo::class, 'todo_user')
            ->withTrashed()
            ->withPivot('status', 'completed')
            ->withTimestamps();
    }

    public function folders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Folder::class);
    }

    public function files(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(FolderFile::class);
    }

    public function chatConversations(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(ChatConversation::class, 'chat_conversation_user', 'user_id', 'conversation_id')
            ->withPivot('hidden_at')
            ->wherePivotNull('hidden_at')
            ->withTimestamps();
    }

    protected static function booted()
    {
        static::saving(function ($user) {
            if (empty($user->name) && (!empty($user->first_name) || !empty($user->last_name))) {
                $user->name = trim("{$user->first_name} {$user->last_name}");
            }
            if (empty($user->status)) {
                $user->status = 'active';
            }
            if (empty($user->role)) {
                $user->role = 'user';
            }
        });
    }
}
