<?php

declare(strict_types=1);

namespace Yard\DigiD;

use Yard\DigiD\Claim\Attributes;

/**
 * Checks that a successful SAML response answers an AuthnRequest of this
 * session and is still valid, before its identity is accepted.
 *
 * DigiD does not bind an artifact to the browser that started the login, so
 * the service provider has to check InResponseTo itself. The times follow the
 * Koppelvlakspecificatie SAML DigiD (§6.5): an assertion is valid for two
 * minutes after it is issued.
 */
class ResponseValidator
{
    /** The allowed difference between our clock and the clock of DigiD, in seconds. */
    public const CLOCK_SKEW = 60;

    /** The maximum age of a response, in seconds. */
    public const MAX_AGE = 120 + self::CLOCK_SKEW;

    public function __construct(protected AuthnRequests $requests)
    {
    }

    /**
     * Get the reason the response is rejected, or null when it is valid.
     */
    public function rejectionReason(Attributes $attributes, ?int $now = null): ?string
    {
        $now ??= time();
        $inResponseTo = $attributes->inResponseTo();

        if (! $this->requests->consume($inResponseTo, $now)) {
            return 'The response does not answer an AuthnRequest of this session.';
        }

        if ($attributes->subjectConfirmationInResponseTo() !== $inResponseTo) {
            return 'The subject confirmation does not answer the same AuthnRequest as the response.';
        }

        if ('' === trim($attributes->bsn()->getNameID())) {
            return 'The assertion has no single NameID.';
        }

        $issueInstant = $attributes->issueInstant();

        if (null === $issueInstant || $now + self::CLOCK_SKEW < $issueInstant || $now - self::MAX_AGE > $issueInstant) {
            return 'The response was not issued recently.';
        }

        $notBefore = $attributes->notBefore();
        $notOnOrAfter = $attributes->notOnOrAfter();
        $subjectNotOnOrAfter = $attributes->subjectConfirmationNotOnOrAfter();

        if (null === $notBefore || null === $notOnOrAfter || null === $subjectNotOnOrAfter) {
            return 'The assertion has no validity period.';
        }

        if ($now + self::CLOCK_SKEW < $notBefore) {
            return 'The assertion is not valid yet.';
        }

        if ($now - self::CLOCK_SKEW >= $notOnOrAfter || $now - self::CLOCK_SKEW >= $subjectNotOnOrAfter) {
            return 'The assertion has expired.';
        }

        return null;
    }
}
