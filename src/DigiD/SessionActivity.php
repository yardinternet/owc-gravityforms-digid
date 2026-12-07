<?php

declare(strict_types=1);

namespace Yard\DigiD;

use Aura\Session\Segment;

/**
 * Tracks the last activity of a DigiD session, to enforce the idle timeout.
 *
 * @since NEXT
 */
class SessionActivity
{
    public function __construct(protected Segment $session, protected int $lifetime)
    {
    }

    /**
     * Whether the session has no last activity, or its last activity is older than the lifetime.
     */
    public function isExpired(?int $now = null): bool
    {
        $lastActivity = $this->session->get('lastActivity');

        if (! is_numeric($lastActivity) || 0 >= (int) $lastActivity) {
            return true;
        }

        return $this->lifetime < (($now ?? time()) - (int) $lastActivity);
    }

    /**
     * Refresh the last activity of a session that has a DigiD identity and has not expired.
     *
     * An expired session is never refreshed: only checkSession() may decide about an expired
     * session, so a request that skips that check cannot revive it.
     */
    public function refresh(?int $now = null): bool
    {
        if (empty($this->session->get('bsn')) || $this->isExpired($now)) {
            return false;
        }

        $this->session->set('lastActivity', $now ?? time());

        return true;
    }
}
