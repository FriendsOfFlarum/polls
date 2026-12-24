<?php

/*
 * This file is part of fof/polls.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Polls\Content;

class PollGroupPage extends PollPage
{
    protected string $setting = 'fof-polls.enablePollGroups';
    protected string $resource = 'poll_groups';
    protected string $route = 'fof.polls.groups.view';
    protected string $titleAttribute = 'name';
}
