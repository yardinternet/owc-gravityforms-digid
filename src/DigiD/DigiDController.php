<?php

declare(strict_types=1);

namespace Yard\DigiD;

use Exception;
use InvalidArgumentException;
use Yard\DigiD\Claim\Attributes;
use function Yard\DigiD\Foundation\Helpers\config;
use function Yard\DigiD\Foundation\Helpers\decrypt;
use function Yard\DigiD\Foundation\Helpers\encrypt;
use function Yard\DigiD\Foundation\Helpers\fake_session_bsn;
use function Yard\DigiD\Foundation\Helpers\resolve;
use function Yard\DigiD\Foundation\Helpers\session_lifetime_in_seconds;
use Yard\DigiD\Traits\Logger;

class DigiDController
{
    use Logger;

    /**
     * Add Content Security Policy (CSP) headers to the response.
     *
     * @since 1.1.4
     */
    private function addContentSecurityPolicyHeaders(): void
    {
        $cspDirectives = [
            'default-src' => 'self',
            'script-src' => 'self',
            'img-src' => 'self',
            'style-src' => 'self',
        ];

        $cspHeader = 'Content-Security-Policy: ';

        foreach ($cspDirectives as $directive => $value) {
            $cspHeader .= sprintf("%s '%s'; ", $directive, $value);
        }

        header($cspHeader);
    }

    /**
     * Handle the request of the ArtifactServiceLocation.
     *
     * @return void
     */
    public function acsResolve()
    {
        $this->addContentSecurityPolicyHeaders();

        if (! isset($_GET['SAMLart'])) {
            return $this->redirectTo();
        }

        /** @var \Aura\Session\Segment $session */
        $session = resolve('session')->getSegment('digid');

        try {
            $responseData = resolve('yard::digid:artifact-binding')
                ->resolveArtifact(esc_attr($_REQUEST['SAMLart']));
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            $session->setFlash('error', __('Something went wrong. Please try again.', config('core.text_domain')));

            return $this->redirectTo();
        }

        try {
            $attributes = new Attributes($responseData);
        } catch (InvalidArgumentException $e) {
            $session->setFlash('error', __('Something went wrong. Please try again.', config('core.text_domain')));

            $this->logException(exception: $e, context: [
                'responseData' => $responseData,
                'message' => $session->get('message'),
                'exception' => $e->getMessage(),
            ]);

            return $this->redirectTo();
        }

        if ($attributes->status()->get()->isSuccess()) {
            $rejectionReason = (new ResponseValidator(new AuthnRequests($session)))->rejectionReason($attributes);

            if (null !== $rejectionReason) {
                $session->setFlash('error', __('Something went wrong. Please try again.', config('core.text_domain')));

                $this->logInfo(message: 'SAML response rejected', context: [
                    'reason' => $rejectionReason,
                    'in_response_to' => $attributes->inResponseTo(),
                ]);

                return $this->redirectTo();
            }
        }

        $session->set('session_id', $attributes->sessionID());
        $session->set('status_code', $attributes->status()->get()->getStatusCode());

        if ($attributes->status()->get()->isSuccess()) {
            if (! $this->regenerateSessionId()) {
                $session->setFlash('error', __('Something went wrong. Please try again.', config('core.text_domain')));

                $this->logInfo(message: 'Session ID could not be regenerated, login aborted', context: [
                    'session_id' => $attributes->sessionID(),
                ]);

                return $this->redirectTo();
            }

            $session->set('bsn', encrypt((string)$attributes->bsn()->getID()));
            $session->set('nameID', encrypt($attributes->bsn()->getNameID()));
            $session->set('lastActivity', time());
        } else {
            $session->set('bsn', '');
            $session->set('nameID', '');
            $session->setFlash('error', $attributes->status()->get()->message());
        }

        $this->logInfo(message: 'Attributes are filled', context: [
            'session_id' => $attributes->sessionID(),
            'status_code' => $attributes->status()->get()->getStatusCode(),
            'bsn' => encrypt((string)$attributes->bsn()->getID()),
            'nameID' => encrypt($attributes->bsn()->getNameID()),
            'message' => $session->get('message'),
        ]);

        return $this->redirectTo();
    }

    /**
     * Give the session a new ID before the identity is stored in it, so a session ID that was known
     * before the login (for example one planted in the visitor's browser) cannot be used afterwards,
     * and neither can a logout token that was issued before the login.
     * The session data is kept and the old session is deleted.
     *
     * Aura does not throw when this fails (for example when headers have already been sent), but
     * returns false and keeps the old ID, so the caller must not store the identity then.
     */
    protected function regenerateSessionId(): bool
    {
        return (new SessionId(resolve('session')))->regenerate();
    }

    /**
     * Redirect to resume_link url in session.
     *
     * @return void
     */
    protected function redirectTo(): void
    {
        $session = resolve('session')->getSegment('digid');

        if (empty($session->get('resume_link'))) {
            $url = home_url('/');
        } else {
            $url = $session->get('resume_link');
        }

        header('Location: ' . $url);
        exit;
    }

    /**
     * Handle the logged out response of the IDP.
     *
     * @return void
     */
    public function loggedOut()
    {
        $this->addContentSecurityPolicyHeaders();
        $SAMLResponse = (isset($_POST['SAMLResponse'])) ?  esc_attr($_POST['SAMLResponse']) : esc_attr($_GET['SAMLResponse']);
        $responseData = @gzinflate(base64_decode($SAMLResponse));

        if (empty($responseData)) {
            return $this->redirectTo();
        }

        /** @var \Aura\Session\Segment $session */
        $session = resolve('session')->getSegment('digid');
        $attributes = null;

        try {
            $attributes = new Attributes($responseData);
        } catch (InvalidArgumentException $e) {
            $this->logException(exception: $e, context: [
                'responseData' => $responseData,
                'message' => $session->get('message'),
                'exception' => $e->getMessage(),
            ]);
        }

        // The signature of the response is not verified, so it is only trusted when it answers
        // the LogoutRequest this session sent. A forged response leaves the session as it is.
        if (! $attributes instanceof Attributes || ! self::logoutGuard()->consumeRequest($attributes->logoutInResponseTo())) {
            $this->redirectTo();

            return;
        }

        if ($attributes->logout()->get()->isSuccess()) {
            $session->set('bsn', '');
            $session->set('nameID', '');

            $this->logInfo(message: 'Customer is logged out', context: [
                'session_id' => $attributes->sessionID(),
                'status_code' => $attributes->logout()->get()->getStatusCode(),
                'bsn' => $attributes->bsn()->getID(),
                'nameID' => $attributes->bsn()->getNameID(),
            ]);
        }

        return $this->redirectTo();
    }

    /**
     * Send the logout request to the IDP.
     *
     * @return void
     */
    public function logOut()
    {
        $this->addContentSecurityPolicyHeaders();

        // Only a logout started from a page of this site carries the token of this session.
        if (! self::logoutGuard()->isValidToken($_GET['token'] ?? null)) {
            $this->redirectTo();

            return;
        }

        $segment = resolve('session')->getSegment('digid');
        $nameID = decrypt($segment->get('nameID', ''));
        (new AuthnRequests($segment))->clear();

        if (config('digid.session.logout_wp_user') && is_user_logged_in()) {
            wp_logout();
        }

        // Clear the local identity before the logout request: the IdP may never send a LogoutResponse.
        // The nameID is kept, it is needed for the logout request and is cleared once the IdP confirms.
        $segment->set('bsn', '');
        $segment->set('lastActivity', '');

        // A new session ID, so the session ID of the logged in session cannot be used afterwards.
        (new SessionId(resolve('session')))->regenerate();

        // If the nameID is empty, we can't send a logout request to the IDP.
        if (empty($nameID)) {
            return $this->redirectTo();
        }

        $settings = resolve('yard::digid::idp-settings');
        $settings->setValue('NameID', $nameID);

        $binding = resolve('yard::digid::redirect-binding')->setSettings($settings);
        $redirectUrl = $binding->getURL('LogoutRequest');

        self::logoutGuard()->rememberRequest($binding->getLastRequestId());

        header('Location: ' . $redirectUrl);
        exit;
    }

    /**
     * Get the URL that logs the visitor out, with the logout token of this session.
     *
     * Without a session there is nothing to log out, so no session is started to add a token.
     *
     * @since NEXT
     */
    public static function logoutUrl(): string
    {
        $url = (string) config('digid.url.logout');
        $session = resolve('session');

        if (! $session->isStarted() && ! $session->isResumable()) {
            return $url;
        }

        return add_query_arg('token', self::logoutGuard()->token(), $url);
    }

    /**
     * @since NEXT
     */
    protected static function logoutGuard(): LogoutGuard
    {
        $session = resolve('session');

        return new LogoutGuard($session->getCsrfToken(), $session->getSegment('digid'));
    }

    public function fakeLogin()
    {
        $bsn = fake_session_bsn();

        if ('' === $bsn) {
            return $this->redirectTo();
        }

        if (! $this->regenerateSessionId()) {
            return $this->redirectTo();
        }

        $session = resolve('session')->getSegment('digid');
        $session->set('bsn', encrypt($bsn));
        $session->set('lastActivity', time());

        return $this->redirectTo();
    }

    /**
     * Keep the session alive.
     *
     * Only a session with a DigiD identity that has not expired is refreshed. This does not rely on
     * checkSession() having run for this request.
     */
    public function keepAlive()
    {
        $session = resolve('session')->getSegment('digid');
        $lifetime = (new DigiDSession(session_lifetime_in_seconds()))->getSessionLifeTime();
        $refreshed = (new SessionActivity($session, $lifetime))->refresh();

        $this->addContentSecurityPolicyHeaders();

        if (! $refreshed) {
            wp_send_json([
                'status' => 'error',
                'message' => 'No active session',
            ], 401);
        }

        wp_send_json([
            'status' => 'success',
            'message' => 'Session refreshed',
        ]);
    }

    /**
     * Generate the metadata required.
     *
     * @return string
     */
    public function metadata(): string
    {
        header('Content-Type: application/xml');
        echo DigiDMetadata::make()->toXML();
        exit;
    }

    /**
     * Start a DigiD login: create the AuthnRequest for this session and send the visitor to DigiD.
     *
     * The AuthnRequest is created when the visitor clicks the login link, not when the page is rendered,
     * so a page with the login link can be cached: the link is the same for every visitor.
     *
     * @since NEXT
     */
    public function login(): void
    {
        try {
            $url = self::getAuthNRequestURL();
        } catch (Exception $e) {
            resolve('session')->getSegment('digid')->setFlash('error', __('Something went wrong. Please try again.', config('core.text_domain')));

            $this->logException(exception: $e, context: ['method' => __METHOD__]);
            $this->redirectTo();

            return;
        }

        header('Location: ' . $url);
        exit;
    }

    /**
     * Get the URL of the login route, which sends the visitor to DigiD.
     *
     * @since NEXT
     */
    public static function loginUrl(): string
    {
        return home_url('/digid/login');
    }

    /**
     * Get the URL of a new AuthnRequest, bound to the session of this visitor.
     *
     * Use loginUrl() for a login link: a page with this URL in it may not be cached, because the
     * AuthnRequest is only valid for the session of this visitor.
     */
    public static function getAuthNRequestURL(): string
    {
        $binding = resolve('yard::digid::redirect-binding');
        $httpResponse = new \Symfony\Component\HttpFoundation\RedirectResponse($binding->getURL());

        (new AuthnRequests(resolve('session')->getSegment('digid')))->add($binding->getLastRequestId());
        self::preventPageCaching();

        return $httpResponse->getTargetUrl();
    }

    /**
     * Keep the response with the AuthnRequest URL out of a page cache. The AuthnRequest belongs to the
     * session of this visitor: a cached copy would hand it to other visitors, whose login then fails.
     *
     * @since NEXT
     */
    protected static function preventPageCaching(): void
    {
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        if (! headers_sent()) {
            nocache_headers();
        }
    }
}
