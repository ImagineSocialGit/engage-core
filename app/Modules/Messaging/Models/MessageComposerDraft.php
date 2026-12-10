<?php

namespace App\Modules\Messaging\Models;

use Illuminate\Database\Eloquent\Model;

final class MessageComposerDraft extends Model
{
    protected $fillable = [
        'user_id',
        'panel',
        'revision',
        'related_to',
        'authoring_option',
        'name',
        'subject',
        'body',
    ];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'revision' => 'integer'];
    }
}