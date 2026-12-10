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
        'creation_method',
        'visited_panels',
        'purpose_choice',
        'channel_choice',
        'source_version_id',
    ];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'revision' => 'integer', 'visited_panels' => 'array', 'source_version_id' => 'integer'];
    }
}