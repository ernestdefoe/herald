<?php

namespace ErnestDefoe\Herald\Emails;

use Carbon\Carbon;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Log\LoggerInterface;

/**
 * Notes that an email view was rendered, at most once a day per view: the
 * cache key is the gate, so a forum sending thousands of notifications writes
 * one small row per kind of email per day, and none while the key lives.
 */
class Seen
{
    public function __construct(
        private Cache $cache,
        private LoggerInterface $log,
    ) {
    }

    public function record(string $view): void
    {
        if (! $this->cache->add('ernestdefoe-herald.seen.'.sha1($view), 1, 86400)) {
            return;
        }

        try {
            EmailSeen::query()->upsert([['view' => mb_substr($view, 0, 190), 'last_seen_at' => Carbon::now()]], ['view'], ['last_seen_at']);
        } catch (\Throwable $e) {
            // Bookkeeping only: never let it stop an email.
            $this->log->warning('Herald could not note a sent email: '.$e->getMessage());
        }
    }
}
