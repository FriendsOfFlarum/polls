<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls;

use Flarum\Database\AbstractModel;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property int               $id
 * @property string            $name
 * @property \Carbon\Carbon    $created_at
 * @property \Carbon\Carbon    $updated_at
 * @property int               $user_id
 * @property \Flarum\User\User $user
 * @property \FoF\Polls\Poll[] $polls
 */
class PollGroup extends AbstractModel
{
    use ScopeVisibilityTrait;
    use HasFactory;

    public $timestamps = true;

    protected $table = 'poll_groups';

    protected $fillable = ['name'];

    public function polls(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        // Without an order, PostgreSQL moves a poll that gets a vote.
        return $this->hasMany(Poll::class, 'poll_group_id')->orderBy('id');
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
