<?php

declare(strict_types=1);

namespace Yard\DigiD;

use Aura\Session\CsrfToken;
use Aura\Session\Segment;

/**
 * Protects the logout routes against requests from other sites.
 *
 * A logout is only started with the token of this session, so a link or image on
 * another site cannot log a visitor out. A LogoutResponse is only accepted when it
 * answers the LogoutRequest this session sent, so a forged response is ignored.
 *
 * @since NEXT
 */
class LogoutGuard
{
    /** The key of the CSRF token for the logout route. */
    public const TOKEN_KEY = 'digid_logout';

    /** The session key of the ID of the pending LogoutRequest. */
    public const REQUEST_ID_KEY = 'logout_request_id';

    public function __construct(protected CsrfToken $token, protected Segment $session)
    {
    }

    /**
     * Get the token that has to be sent along to start a logout.
     */
    public function token(): string
    {
        return (string) $this->token->getValue(self::TOKEN_KEY);
    }

    /**
     * Whether the value is the logout token of this session.
     */
    public function isValidToken(mixed $value): bool
    {
        return is_string($value) && '' !== $value && $this->token->isValid($value, self::TOKEN_KEY);
    }

    /**
     * Remember the ID of the LogoutRequest that was sent from this session.
     */
    public function rememberRequest(string $id): void
    {
        $this->session->set(self::REQUEST_ID_KEY, $id);
    }

    /**
     * Whether the ID belongs to the pending LogoutRequest of this session. The pending
     * request is forgotten when it matches, so a response can only be used once.
     */
    public function consumeRequest(string $inResponseTo): bool
    {
        $pending = $this->session->get(self::REQUEST_ID_KEY, '');

        if (! is_string($pending) || '' === $pending || ! hash_equals($pending, $inResponseTo)) {
            return false;
        }

        $this->session->set(self::REQUEST_ID_KEY, '');

        return true;
    }
}
