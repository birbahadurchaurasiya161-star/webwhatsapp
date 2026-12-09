<?php

use App\Models\User;
use App\Support\Inbox\InboxChannels;
use Illuminate\Support\Facades\Broadcast;

/*
 * Private channels (Reverb)। Tenant ulid client से आता है — कभी भरोसा नहीं:
 * InboxChannels::authorize membership + permission database से जाँचता है।
 */

Broadcast::channel('inbox.{tenant}.all', fn (User $user, string $tenant) => InboxChannels::authorize($user, $tenant));

Broadcast::channel('inbox.{tenant}.user.{user}', fn (User $user, string $tenant, string $userUlid) => InboxChannels::authorize($user, $tenant, $userUlid));
