<?php

declare(strict_types=1);

namespace Yard\DigiD;

use GFAddOn;
use GFForms;
use GoGentoOSS\SAMLBase\Metadata\ResolveService;
use OWC\IdpUserData\DigiDUserDataInterface;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use Yard\DigiD\Binding\Artifact;
use Yard\DigiD\Binding\RandomUniqueID;
use Yard\DigiD\Binding\Redirect;
use function Yard\DigiD\Foundation\Helpers\config;
use function Yard\DigiD\Foundation\Helpers\decrypt;
use function Yard\DigiD\Foundation\Helpers\fake_session_bsn;
use function Yard\DigiD\Foundation\Helpers\make;
use function Yard\DigiD\Foundation\Helpers\resolve;
use function Yard\DigiD\Foundation\Helpers\rootCertificate;
use function Yard\DigiD\Foundation\Helpers\session_lifetime_in_seconds;
use function Yard\DigiD\Foundation\Helpers\view;
use Yard\DigiD\Foundation\Plugin;
use Yard\DigiD\Foundation\ServiceProvider;
use Yard\DigiD\UserData\DigiDUserData;

class DigiDServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        $gravityForm = new GravityForms;
        $gravityForm->registerField();
        $this->registerSettingsAddon();

        add_action('init', $this->registerAssets(...));
        // Before Gravity Forms processes a submission on admin_init (priority 9). Registered before the
        // is_admin() return below, because is_admin() is also true for an AJAX submission via admin-ajax.php.
        add_action('admin_init', $gravityForm->ignoreDraftTokenOfOtherSession(...), 8);

        if (is_admin()) {
            add_action('admin_enqueue_scripts', $this->loadAdminAssets(...));

            return;
        }

        // Runs before registerRoutes() so expired sessions are handled before
        // any DigiD route (e.g. keep_alive) can refresh them.
        add_action('wp_loaded', $this->checkSession(...), 9);
        add_action('wp_loaded', $this->registerRoutes(...));
        add_action('wp_enqueue_scripts', $this->loadAssets(...));
        add_action('wp_body_open', $this->addModalHTML(...));
        // Before Gravity Forms processes a submission on wp (priority 9), and so also before it shows a draft.
        add_action('wp', $gravityForm->ignoreDraftTokenOfOtherSession(...), 8);
        add_filter('gform_pre_render', $gravityForm->clearFormOnFirstRender(...));
        add_filter('gform_form_tag', $gravityForm->addCountDownHTML(...), 10, 2);
        add_filter('gform_field_validation', $gravityForm->optionalIDPs(...), 10, 4);
        add_filter('gform_submit_button', $gravityForm->handleSubmitIfLoginOnlyForm(...), 10, 2);
        add_action('gform_after_submission', $gravityForm->clearFormAfterSubmission(...), 10, 2);
        add_filter('owc_digid_is_logged_in', $this->setIsLoggedIn(...), 10, 1);
        add_filter('owc_digid_userdata', $this->setUserData(...), 10, 1);

        $this->loadResolvers();
    }

    public function registerRoutes(): void
    {
        $controller = resolve(\Yard\DigiD\DigiDController::class);

        resolve('route')->get('/digid/acs', [$controller, 'acsResolve']);
        resolve('route')->get('/digid/login', [$controller, 'login']);
        resolve('route')->get('/digid/logged_out', [$controller, 'loggedOut']);
        resolve('route')->get('/digid/logout', [$controller, 'logOut']);
        resolve('route')->get('/digid/metadata', [$controller, 'metadata']);

        if ('' !== fake_session_bsn()) {
            resolve('route')->get('/digid/fake_login', [$controller, 'fakeLogin']);
        }

        resolve('route')->get('/digid/keep_alive', [$controller, 'keepAlive']);
    }

    public function setIsLoggedIn(bool $isLoggedIn): bool
    {
        if (! empty(resolve('session')->getSegment('digid')->get('bsn', ''))) {
            $isLoggedIn = true;
        }

        return $isLoggedIn;
    }

    public function setUserData(?DigiDUserDataInterface $userData): ?DigiDUserDataInterface
    {
        $bsn = resolve('session')->getSegment('digid')->get('bsn', '');

        if (! empty($bsn)) {
            $userData = new DigiDUserData(decrypt($bsn));
        }

        return $userData;
    }

    /**
     * Load the public assets.
     */
    public function loadAssets(): void
    {
        $session = resolve('session')->getSegment('digid');

        if ($session->get('lastActivity')) {
            $digiDSession = new DigiDSession(session_lifetime_in_seconds());

            wp_add_inline_script('gravityforms_digid', 'var owcGfDigidSession = ' . wp_json_encode([
                'sessionTTL' => $digiDSession->getSessionLifeTime(),
                'lastActivity' => (int) $session->get('lastActivity'),
                'logoutLink' => DigiDController::logoutUrl(),
            ]) . ';', 'before');
        }

        wp_enqueue_script('gravityforms_digid');
        wp_enqueue_style('gravityforms_digid');
    }

    /**
     * Registered on both frontend and admin: the blocks reference the style
     * handle from block.json and the Gravity Forms form editor preview renders
     * the same digidField.php template.
	 *
	 * @since NEXT
     */
    public function registerAssets(): void
    {
        $asset = require GF_DIGID_ROOT_PATH . '/build/owc-gf-digid.asset.php';

        wp_register_script('gravityforms_digid', plugins_url('build/owc-gf-digid.js', GF_DIGID_PLUGIN_FILE), $asset['dependencies'], $asset['version']);
        wp_register_style('gravityforms_digid', Plugin::getInstance()->resourceUrl('owc-gf-digid.css', 'css'), [], Plugin::VERSION);
    }

	/**
	 * @since NEXT
	 */
    public function loadAdminAssets(): void
    {
        wp_enqueue_style('gravityforms_digid');
    }

    public function addModalHTML(): void
    {
        echo view('digid/modal.php', [ 'logoutLink' => DigiDController::logoutUrl()]);
    }

    private function registerSettingsAddon(): void
    {
        if (! method_exists('\GFForms', 'include_addon_framework')) {
            return;
        }

        GFForms::include_addon_framework();
        GFAddOn::register(GravityFormsAddon::class);
        GravityFormsAddon::get_instance();
    }

    /**
     * Load all the dependencies.
     */
    private function loadResolvers(): void
    {
        make('yard::guzzle-http', function () {
            $options = [
                'cert' => config('digid.certificate.public'),
                'ssl_key' => config('digid.certificate.private'),
            ];

            if ($root = rootCertificate()) {
                $options['verify'] = $root;
            }

            return new \GuzzleHttp\Client($options);
        });

        make('yard::digid:signing-certificate', function () {
            $certificate = new \GoGentoOSS\SAMLBase\Certificate();
            $certificate->setPublicKey(config('digid.certificate.public'), true);
            $certificate->setPrivateKey(config('digid.certificate.private'), true);

            return $certificate;
        });

        make('yard::digid::signature', function () {
            $signature = new \GoGentoOSS\SAMLBase\Security\Signature();
            $signature->setSigningAlgorithm(XMLSecurityDSig::SHA1);
            $signature->setCertificate(resolve('yard::digid:signing-certificate'));

            return $signature;
        });

        make('\GoGentoOSS\SAMLBase\Metadata\ResolveService', function () {
            $service = new ResolveService();
            $service->setClient(resolve('yard::guzzle-http'));

            return $service;
        });

        make('yard::digid::idp-settings', function () {
            $metaData = $this->getMetadata();

            return (new \GoGentoOSS\SAMLBase\Configuration\Settings())
                ->setValues([
                    'NameID' => config('digid.issuer'),
                    'Issuer' => config('digid.issuer'),
                    'MetadataExpirationTime' => 604800,
                    'SPReturnUrl' => config('digid.url.acs'),
                    'ForceAuthn' => 'false',
                    'IsPassive' => 'false',
                    'NameIDFormat' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified',
                    'ComparisonLevel' => 'minimum',
                    'Destination' => $metaData['SingleSignOnServiceRedirect']['Location'],
                    'ArtifactResolve' => $metaData['ArtifactResolutionService']['Location'],
                ]);
        });

        make('yard::digid::redirect-binding', function () {
            $redirect = new Redirect;
            $redirect->setMetadata($this->getMetadata());
            $redirect->setUniqueIdService(new RandomUniqueID);
            $redirect->setTimestampService(resolve('\GoGentoOSS\SAMLBase\Configuration\Timestamp'));
            $redirect->setSignatureService(resolve('yard::digid::signature'));
            $redirect->setSettings(resolve('yard::digid::idp-settings'));
            $redirect->setHttpService(resolve('yard::guzzle-http'));

            return $redirect;
        });

        make('yard::digid:artifact-binding', function () {
            $artifact = new Artifact;
            $artifact->setMetadata($this->getMetadata());
            $artifact->setUniqueIdService(new RandomUniqueID);
            $artifact->setTimestampService(resolve('\GoGentoOSS\SAMLBase\Configuration\Timestamp'));
            $artifact->setSignatureService(resolve('yard::digid::signature'));
            $artifact->setSettings(resolve('yard::digid::idp-settings'));
            $artifact->setHttpService(resolve('yard::guzzle-http'));

            return $artifact;
        });
    }

    private function getMetadata(): mixed
    {
        $metadataKey = sprintf('%s-%s', 'digid::metadata', md5(config('digid.url.idp.metadata')));

        if (false === ($metadata = get_transient($metadataKey))) {
            $metadata = resolve('\GoGentoOSS\SAMLBase\Metadata\ResolveService')->resolve(resolve('\GoGentoOSS\SAMLBase\Metadata\IDPMetadata'), config('digid.url.idp.metadata'));
            set_transient($metadataKey, $metadata, 12 * HOUR_IN_SECONDS);
        }

        return $metadata;
    }

    public function checkSession(): void
    {
        // Block editor previews must not refresh or expire the session. The raw request
        // can only postpone the check until the route is parsed, never skip it: the
        // DigiD routes run on wp_loaded and exit before parse_request, so for them the
        // check always runs now.
        if (! $this->isDigiDRoute() && $this->isBlockRendererRequest()) {
            add_action('parse_request', $this->checkSessionUnlessBlockRenderer(...), 0);

            return;
        }

        $this->expireOrRefreshSession();
    }

    /**
     * Run the session check, unless the parsed request is a ServerSideRender preview of a block.
     *
     * @since NEXT
     */
    public function checkSessionUnlessBlockRenderer(\WP $wp): void
    {
        $route = '/' . ltrim((string) ($wp->query_vars['rest_route'] ?? ''), '/');

        if (str_starts_with($route, '/wp/v2/block-renderer/')) {
            return;
        }

        $this->expireOrRefreshSession();
    }

    /**
     * Log out an expired session, or refresh the last activity of an active one.
     *
     * @since NEXT
     */
    private function expireOrRefreshSession(): void
    {
        $session = resolve('session')->getSegment('digid');

        if (! $session->get('lastActivity')) {
            // Every login sets lastActivity together with the BSN. A BSN without it is a session that expired
            // before this check cleared the identity (or one that was never timed), so it is not trusted.
            if ($session->get('bsn')) {
                $session->set('bsn', '');
            }

            return;
        }

        $lifetime = (new DigiDSession(session_lifetime_in_seconds()))->getSessionLifeTime();

        if ((new SessionActivity($session, $lifetime))->isExpired()) {
            // Clear the local identity right away: the logout round trip with the IdP may never complete,
            // and without lastActivity this check is skipped on every next request.
            $session->set('bsn', '');
            $session->set('lastActivity', '');

            // A new session ID, so the session ID of the expired session cannot be used afterwards.
            (new SessionId(resolve('session')))->regenerate();

            header('Location: ' . DigiDController::logoutUrl());

            exit;
        }

        $session->set('lastActivity', time());
    }

    /**
     * Whether the request is for one of the routes of this plugin, such as /digid/keep_alive.
     *
     * @since NEXT
     */
    private function isDigiDRoute(): bool
    {
        $router = resolve('route');

        return str_starts_with($router->getRoute(), $router->getRootPath() . '/digid/');
    }

    /**
     * Whether the raw request looks like a ServerSideRender preview request for a block.
     *
     * REST_REQUEST and the parsed rest_route are only available after
     * parse_request, which runs after wp_loaded, so the route is derived
     * from the raw request instead. Because the raw request is controlled
     * by the visitor, this only decides to postpone the session check.
	 *
	 * @since NEXT
     */
    private function isBlockRendererRequest(): bool
    {
        return str_starts_with($this->currentRestRoute(), '/wp/v2/block-renderer/');
    }

	/**
	 * @since NEXT
	 */
    private function currentRestRoute(): string
    {
        if (isset($_GET['rest_route'])) {
            return '/' . ltrim(sanitize_text_field(wp_unslash($_GET['rest_route'])), '/');
        }

        $restPath = trailingslashit((string) wp_parse_url(rest_url(), PHP_URL_PATH));

        // Without pretty permalinks rest_url() is "/?rest_route=/", whose path
        // "/" would match every request; that case is covered by rest_route above.
        if ('/' === $restPath) {
            return '';
        }

        $requestPath = (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        if (! str_starts_with(trailingslashit($requestPath), $restPath)) {
            return '';
        }

        return '/' . ltrim(substr($requestPath, strlen($restPath)), '/');
    }
}
