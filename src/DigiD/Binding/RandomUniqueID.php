<?php

declare(strict_types=1);

namespace Yard\DigiD\Binding;

use GoGentoOSS\SAMLBase\Configuration\UniqueID;

/**
 * Generates the IDs of SAML requests with a cryptographically secure random generator.
 *
 * The UniqueID of SAMLBase derives the ID from uniqid() and mt_rand(), which can be
 * predicted. The ID of a LogoutRequest is what a LogoutResponse has to answer to be
 * accepted, so it must not be possible to guess it.
 *
 * @since NEXT
 */
class RandomUniqueID extends UniqueID
{
    protected string $uniqueID = '';

    /**
     * Generate a new ID. It always starts with a letter or an underscore, as the ID of
     * a SAML message has to.
     *
     * @param string $prefix
     * @param string $algorithm Not used: the ID is random, not a hash.
     */
    public function generate($prefix = 'SAMLBase', $algorithm = 'sha256'): string
    {
        $this->setPrefix($prefix);

        $this->uniqueID = ('' === (string) $this->prefix ? '_' : $this->prefix) . bin2hex(random_bytes(32));

        return $this->uniqueID;
    }

    public function __toString(): string
    {
        return $this->uniqueID;
    }
}
