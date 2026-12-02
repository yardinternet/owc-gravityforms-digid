<?php

declare(strict_types=1);

namespace Yard\DigiD;

use InvalidArgumentException;
use Yard\DigiD\Claim\Attributes;
use function Yard\DigiD\Foundation\Helpers\config;
use function Yard\DigiD\Foundation\Helpers\decrypt;
use function Yard\DigiD\Foundation\Helpers\encrypt;
use function Yard\DigiD\Foundation\Helpers\env;
use function Yard\DigiD\Foundation\Helpers\resolve;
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
                'resume_link' => $session->get('resume_link'),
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
                    'resume_link' => $session->get('resume_link'),
                ]);

                return $this->redirectTo();
            }
        }

        $session->set('session_id', $attributes->sessionID());
        $session->set('status_code', $attributes->status()->get()->getStatusCode());

        if ($attributes->status()->get()->isSuccess()) {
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
            'resume_link' => $session->get('resume_link'),
            'message' => $session->get('message'),
        ]);

        return $this->redirectTo();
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

        try {
            $attributes = new Attributes($responseData);
        } catch (InvalidArgumentException $e) {
            $this->logException(exception: $e, context: [
                'responseData' => $responseData,
                'resume_link' => $session->get('resume_link'),
                'message' => $session->get('message'),
                'exception' => $e->getMessage(),
            ]);
        }

        if ($attributes instanceof Attributes && $attributes->logout()->get()->isSuccess()) {
            $session->set('bsn', '');
            $session->set('nameID', '');

            $this->logInfo(message: 'Customer is logged out', context: [
                'session_id' => $attributes->sessionID(),
                'status_code' => $attributes->logout()->get()->getStatusCode(),
                'bsn' => $attributes->bsn()->getID(),
                'nameID' => $attributes->bsn()->getNameID(),
                'resume_link' => $session->get('resume_link'),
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
        $segment = resolve('session')->getSegment('digid');
        $nameID = decrypt($segment->get('nameID', ''));
        (new AuthnRequests($segment))->clear();

        if (config('digid.session.logout_wp_user') && is_user_logged_in()) {
            wp_logout();
        }

        // If the nameID is empty, we can't send a logout request to the IDP.
        if (empty($nameID)) {
            $segment->set('bsn', ''); // But we can clear bsn from the session.

            return $this->redirectTo();
        }

        $settings = resolve('yard::digid::idp-settings');
        $settings->setValue('NameID', $nameID);

        $redirectUrl = resolve('yard::digid::redirect-binding')
            ->setSettings($settings)
            ->getURL('LogoutRequest');

        header('Location: ' . $redirectUrl);
        exit;
    }

    public function fakeLogin()
    {
        $session = resolve('session')->getSegment('digid');
        $session->set('bsn', encrypt(env('DIGID_FAKE_SESSION', '')));
        $session->set('lastActivity', time());

        return $this->redirectTo();
    }

    /**
     * Keep the session alive.
     */
    public function keepAlive()
    {
        $session = resolve('session')->getSegment('digid');
        $session->set('lastActivity', time());
        $this->addContentSecurityPolicyHeaders();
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
     * Display a listing of the resource.
     *
     * @return string
     */
    public static function getAuthNRequestURL(): string
    {
        $binding = resolve('yard::digid::redirect-binding');
        $httpResponse = new \Symfony\Component\HttpFoundation\RedirectResponse($binding->getURL());

        (new AuthnRequests(resolve('session')->getSegment('digid')))->add($binding->getLastRequestId());

        return $httpResponse->getTargetUrl();
    }
}
