<?php

declare(strict_types=1);

namespace Yard\DigiD;

use Aura\Session\Session;

/**
 * Gives the session a new ID, so a session ID or token that was known before cannot be used afterwards.
 *
 * @since NEXT
 */
class SessionId
{
    public function __construct(protected Session $session)
    {
    }

    /**
     * Give the session a new ID. The session data is kept and the old session is deleted.
     *
     * Aura regenerates the CSRF values, such as the logout token, only for a CSRF token object that
     * was created in this request, so it is created first.
     *
     * Aura does not throw when this fails (for example when headers have already been sent), but
     * returns false and keeps the old ID.
     */
    public function regenerate(): bool
    {
        if (! $this->session->isStarted() && ! $this->session->start()) {
            return false;
        }

        $this->session->getCsrfToken();

        return (bool) $this->session->regenerateId();
    }
}
