<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD;

use Aura\Session\CsrfToken;
use Aura\Session\Randval;
use Aura\Session\Segment;
use Mockery;
use Yard\DigiD\Claim\Attributes;
use Yard\DigiD\LogoutGuard;

class LogoutGuardTest extends TestCase
{
    private array $csrf = [];

    private array $data = [];

    private LogoutGuard $guard;

    protected function setUp(): void
    {
        $this->csrf = [];
        $this->data = [];

        $this->guard = new LogoutGuard(
            new CsrfToken($this->segment($this->csrf), new Randval()),
            $this->segment($this->data)
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    /** @test */
    public function it_accepts_the_logout_token_of_this_session(): void
    {
        $this->assertTrue($this->guard->isValidToken($this->guard->token()));
    }

    /** @test */
    public function it_rejects_a_missing_or_wrong_logout_token(): void
    {
        $this->guard->token();

        $this->assertFalse($this->guard->isValidToken(null));
        $this->assertFalse($this->guard->isValidToken(''));
        $this->assertFalse($this->guard->isValidToken(['array']));
        $this->assertFalse($this->guard->isValidToken('token-of-another-session'));
    }

    /** @test */
    public function it_keeps_the_logout_token_apart_from_the_default_csrf_token(): void
    {
        $this->guard->token();

        $this->assertArrayHasKey(LogoutGuard::TOKEN_KEY, $this->csrf);
        $this->assertArrayNotHasKey('value', $this->csrf);
    }

    /** @test */
    public function it_accepts_a_response_to_the_pending_logout_request_once(): void
    {
        $this->guard->rememberRequest('_logout_request');

        $this->assertTrue($this->guard->consumeRequest('_logout_request'));
        $this->assertFalse($this->guard->consumeRequest('_logout_request'));
    }

    /** @test */
    public function it_rejects_a_response_to_another_request(): void
    {
        $this->guard->rememberRequest('_logout_request');

        $this->assertFalse($this->guard->consumeRequest('_another_request'));
        $this->assertFalse($this->guard->consumeRequest(''));
        $this->assertTrue($this->guard->consumeRequest('_logout_request'));
    }

    /** @test */
    public function it_rejects_a_response_without_a_pending_logout_request(): void
    {
        $this->assertFalse($this->guard->consumeRequest(''));
        $this->assertFalse($this->guard->consumeRequest('_logout_request'));
    }

    /** @test */
    public function it_reads_the_request_id_a_logout_response_answers(): void
    {
        $attributes = new Attributes($this->logoutResponse('InResponseTo="_logout_request"'));

        $this->assertSame('_logout_request', $attributes->logoutInResponseTo());
        $this->assertTrue($attributes->logout()->get()->isSuccess());
    }

    /** @test */
    public function it_reads_no_request_id_from_a_logout_response_without_one(): void
    {
        $attributes = new Attributes($this->logoutResponse(''));

        $this->assertSame('', $attributes->logoutInResponseTo());
    }

    private function logoutResponse(string $inResponseTo): string
    {
        return <<<XML
            <samlp:LogoutResponse xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_response" Version="2.0" IssueInstant="2026-12-07T10:00:00Z" {$inResponseTo}>
                <saml:Issuer>https://was-preprod1.digid.nl/saml/idp/metadata</saml:Issuer>
                <samlp:Status>
                    <samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/>
                </samlp:Status>
            </samlp:LogoutResponse>
            XML;
    }

    private function segment(array &$data): Segment
    {
        $segment = Mockery::mock(Segment::class);
        $segment->shouldReceive('get')->andReturnUsing(function ($key, $default = null) use (&$data) {
            return $data[$key] ?? $default;
        });
        $segment->shouldReceive('set')->andReturnUsing(function ($key, $value) use (&$data) {
            $data[$key] = $value;
        });

        return $segment;
    }
}
