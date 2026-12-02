<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A browser that allowed desktop notifications for one person. */
class PushSubscription extends Model
{
    protected $fillable = ['user_id', 'endpoint_hash', 'endpoint', 'public_key', 'auth_token', 'content_encoding', 'user_agent'];
}
