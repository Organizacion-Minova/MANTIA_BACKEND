<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'last_name', 'email', 'password', 'status', 'is_active', 'document_type', 'document_number', 'signature_path'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasRoles;

    // La URL de la foto viaja en el JSON del usuario
    protected $appends = ['photo_url', 'signature_url'];

    protected function photoUrl(): Attribute
    {
        return Attribute::get(
            fn () => ($this->attributes['photo_path'] ?? null)
                ? url('storage/' . $this->attributes['photo_path'])
                : null
        );
    }

    protected function signatureUrl(): Attribute
    {
        return Attribute::get(
            fn () => ($this->attributes['signature_path'] ?? null)
                ? url('storage/' . $this->attributes['signature_path'])
                : null
        );
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'verification_expires_at' => 'datetime', // <-- AGREGADO: corrige el error isPast() on string
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }
}