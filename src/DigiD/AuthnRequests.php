<?php

declare(strict_types=1);

namespace Yard\DigiD;

use Aura\Session\Segment;

/**
 * Keeps the IDs of the AuthnRequests this session sent to DigiD, so a SAML
 * response is only accepted in the browser that started the login.
 *
 * The login link is built when a page renders, so every rendered login button
 * adds an ID. A few recent IDs are kept, so a visitor with more than one tab
 * open can still log in.
 */
class AuthnRequests
{
    public const SESSION_KEY = 'authn_requests';

    /** The maximum number of pending requests kept per session. */
    public const MAX_PENDING = 10;

    /** How long a pending request can be answered, in seconds. */
    public const LIFETIME = 3600;

    public function __construct(protected Segment $session)
    {
    }

    /**
     * Remember the ID of an AuthnRequest that was sent from this session.
     */
    public function add(string $id, ?int $now = null): void
    {
        if ('' === $id) {
            return;
        }

        $now ??= time();
        $pending = $this->pending($now);
        unset($pending[$id]);
        $pending[$id] = $now;

        $this->session->set(self::SESSION_KEY, array_slice($pending, -self::MAX_PENDING, null, true));
    }

    /**
     * Check if the ID belongs to a pending AuthnRequest of this session, and
     * remove it, so a response can only be used once.
     */
    public function consume(string $id, ?int $now = null): bool
    {
        $pending = $this->pending($now ?? time());
        $found = '' !== $id && isset($pending[$id]);
        unset($pending[$id]);

        $this->session->set(self::SESSION_KEY, $pending);

        return $found;
    }

    /**
     * Forget all pending requests, for example on logout, so a login that was
     * started before cannot be completed afterwards.
     */
    public function clear(): void
    {
        $this->session->set(self::SESSION_KEY, []);
    }

    /**
     * Get the pending requests that have not expired, as ID => time sent.
     *
     * @return array<string, int>
     */
    protected function pending(int $now): array
    {
        $pending = $this->session->get(self::SESSION_KEY, []);

        if (! is_array($pending)) {
            return [];
        }

        return array_filter(
            $pending,
            fn ($sentAt, $id): bool => is_string($id) && is_int($sentAt) && $now - self::LIFETIME < $sentAt,
            ARRAY_FILTER_USE_BOTH
        );
    }
}
