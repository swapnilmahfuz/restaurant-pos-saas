<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** A customer account of the whole platform: one mobile number works for every restaurant that offers home delivery. */
class ShopCustomer extends Authenticatable
{
    protected $fillable = ['name', 'phone', 'email', 'password'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }
}
