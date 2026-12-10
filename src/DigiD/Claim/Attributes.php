<?php

declare(strict_types=1);

namespace Yard\DigiD\Claim;

use GoGentoOSS\SAMLBase\Configuration\SessionID;
use InvalidArgumentException;
use SimpleXMLElement;

class Attributes implements ClaimInterface
{
    const ARTIFACT_STATUSCODE = '//samlp:ArtifactResponse//samlp:Status//samlp:StatusCode';
    const LOGOUT_STATUSCODE = '//samlp:LogoutResponse//samlp:Status//samlp:StatusCode';
    const LOGOUT_RESPONSE = '//samlp:LogoutResponse';
    const NAME_ID = '//samlp:ArtifactResponse/samlp:Response/saml:Assertion/saml:Subject/saml:NameID';
    const RESPONSE = '//samlp:ArtifactResponse/samlp:Response';
    const SUBJECT_CONFIRMATION_DATA = '//samlp:ArtifactResponse/samlp:Response/saml:Assertion/saml:Subject/saml:SubjectConfirmation/saml:SubjectConfirmationData';
    const CONDITIONS = '//samlp:ArtifactResponse/samlp:Response/saml:Assertion/saml:Conditions';

    /** @var string */
    protected $response;

    /** @var SimpleXMLElement */
    protected $xml;

    /** @var string */
    public function __construct(string $response)
    {
        $this->response = $response;
        $this->xml = simplexml_load_string($this->response);
        if ($this->isInvalidXML()) {
            throw new InvalidArgumentException('Data is invalid', 400);
        }
        $this->xml->registerXPathNamespace('samlp', 'urn:oasis:names:tc:SAML:2.0:protocol');
        $this->xml->registerXPathNamespace('saml', 'urn:oasis:names:tc:SAML:2.0:assertion');
    }

    /**
     * Check if reponse is not false.
     *
     * @return bool
     */
    protected function isInvalidXML(): bool
    {
        return (false === $this->xml);
    }

    /**
     * Get the BSN object from the NameID of the assertion of the response.
     *
     * The BSN is empty when the assertion has no NameID or more than one.
     *
     * @return BSN
     */
    public function bsn(): BSN
    {
        $nameIDs = $this->query(self::NAME_ID) ?: [];

        return new BSN(1 === count($nameIDs) ? $nameIDs : []);
    }

    /**
     * Return status code of response.
     *
     * @return Status
     */
    public function status(): Status
    {
        return new Status($this->query(self::ARTIFACT_STATUSCODE));
    }

    /**
     * Return logout status of response.
     *
     * @return Logout
     */
    public function logout(): Logout
    {
        return new Logout($this->query(self::LOGOUT_STATUSCODE));
    }

    /**
     * Get the ID of the LogoutRequest the LogoutResponse answers, or an empty string.
     *
     * @since NEXT
     */
    public function logoutInResponseTo(): string
    {
        $responses = $this->query(self::LOGOUT_RESPONSE) ?: [];

        if (1 !== count($responses)) {
            return '';
        }

        return (string) ($responses[0]->attributes()->InResponseTo ?? '');
    }

    /**
     * Return session ID.
     *
     * @return string
     */
    public function sessionID(): string
    {
        return (new SessionID())->getSessionIdFromDocument($this->response);
    }

    /**
     * Get the ID of the AuthnRequest the response answers.
     */
    public function inResponseTo(): string
    {
        return $this->attribute(self::RESPONSE, 'InResponseTo');
    }

    /**
     * Get the ID of the AuthnRequest the subject confirmation of the assertion answers.
     */
    public function subjectConfirmationInResponseTo(): string
    {
        return $this->attribute(self::SUBJECT_CONFIRMATION_DATA, 'InResponseTo');
    }

    /**
     * Get the time the response was issued.
     */
    public function issueInstant(): ?int
    {
        return $this->time(self::RESPONSE, 'IssueInstant');
    }

    /**
     * Get the time from which the assertion is valid.
     */
    public function notBefore(): ?int
    {
        return $this->time(self::CONDITIONS, 'NotBefore');
    }

    /**
     * Get the time from which the assertion is no longer valid.
     */
    public function notOnOrAfter(): ?int
    {
        return $this->time(self::CONDITIONS, 'NotOnOrAfter');
    }

    /**
     * Get the time from which the subject confirmation is no longer valid.
     */
    public function subjectConfirmationNotOnOrAfter(): ?int
    {
        return $this->time(self::SUBJECT_CONFIRMATION_DATA, 'NotOnOrAfter');
    }

    /**
     * Get an attribute of the single element at the path, or an empty string.
     */
    protected function attribute(string $path, string $name): string
    {
        $elements = $this->query($path) ?: [];

        if (1 !== count($elements)) {
            return '';
        }

        return (string) ($elements[0]->attributes()->{$name} ?? '');
    }

    /**
     * Get a time attribute of the single element at the path as a timestamp.
     *
     * SAML times are UTC without a time zone offset, for example 2023-11-20T14:23:16Z,
     * optionally with fractional seconds. Anything else, such as a relative expression
     * like "now" or a date PHP would correct, like 2023-02-30, is rejected.
     */
    protected function time(string $path, string $name): ?int
    {
        $value = $this->attribute($path, $name);

        if (1 !== preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?Z\z/', $value, $matches)) {
            return null;
        }

        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $matches[1], new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();

        if (false === $time || (is_array($errors) && (0 < $errors['warning_count'] || 0 < $errors['error_count']))) {
            return null;
        }

        return $time->getTimestamp();
    }

    /**
     * Query the XML
     *
     * @param string $path
     *
     * @return array
     */
    protected function query(string $path): array
    {
        return $this->xml->xpath($path);
    }
}
