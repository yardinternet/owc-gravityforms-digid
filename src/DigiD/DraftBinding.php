<?php

declare(strict_types=1);

namespace Yard\DigiD;

use Aura\Session\Segment;

/**
 * Binds the Gravity Forms drafts this plugin creates to the session of the visitor.
 *
 * Before a visitor logs in with DigiD, the DigiD login field saves the form as a draft,
 * so the visitor returns to the same form after the login. Gravity Forms lets anyone
 * with the token of a draft open it, so the draft holds a marker of the session that
 * created it, and only that session can resume it with the token.
 *
 * A draft the visitor saves later with Save and Continue no longer holds the marker,
 * and then works like any other Gravity Forms draft.
 *
 * @since NEXT
 */
class DraftBinding
{
    /** The key of the marker in the draft submission. */
    public const MARKER_KEY = 'owc_gravityforms_digid_draft';

    /** The session key of the secret the marker is derived from. */
    public const SESSION_KEY = 'draft_key';

    public function __construct(protected Segment $session)
    {
    }

    /**
     * Add the marker of this session to a draft submission.
     */
    public function bind(string $submissionJson): string
    {
        $submission = json_decode($submissionJson, true);

        if (! is_array($submission)) {
            return $submissionJson;
        }

        $submission[self::MARKER_KEY] = $this->marker($this->secret(true));

        return (string) json_encode($submission);
    }

    /**
     * Whether this session may resume the draft submission.
     *
     * Drafts without a marker were not created by this plugin and are left to Gravity Forms.
     */
    public function allows(string $submissionJson): bool
    {
        $submission = json_decode($submissionJson, true);

        if (! is_array($submission) || ! array_key_exists(self::MARKER_KEY, $submission)) {
            return true;
        }

        $secret = $this->secret(false);

        return '' !== $secret
            && is_string($submission[self::MARKER_KEY])
            && hash_equals($this->marker($secret), $submission[self::MARKER_KEY]);
    }

    protected function marker(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Get the secret of this session, and create it when asked.
     */
    protected function secret(bool $create): string
    {
        $secret = $this->session->get(self::SESSION_KEY, '');

        if (is_string($secret) && '' !== $secret) {
            return $secret;
        }

        if (! $create) {
            return '';
        }

        $secret = bin2hex(random_bytes(32));
        $this->session->set(self::SESSION_KEY, $secret);

        return $secret;
    }
}
