<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD;

use Aura\Session\CsrfTokenFactory;
use Aura\Session\Phpfunc;
use Aura\Session\Randval;
use Aura\Session\SegmentFactory;
use Aura\Session\Session;
use Yard\DigiD\LogoutGuard;
use Yard\DigiD\SessionId;

class SessionIdTest extends TestCase
{
    private array $sessionData = [];

    protected function setUp(): void
    {
        $this->sessionData = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionData;
    }

    /** @test */
    public function it_invalidates_a_logout_token_that_was_issued_in_an_earlier_request(): void
    {
        $token = $this->session()->getCsrfToken()->getValue(LogoutGuard::TOKEN_KEY);

        // The login is a later request, with a session object of its own.
        $session = $this->session();
        $this->assertTrue((new SessionId($session))->regenerate());

        $this->assertFalse($session->getCsrfToken()->isValid($token, LogoutGuard::TOKEN_KEY));
    }

    /** @test */
    public function it_keeps_the_session_data(): void
    {
        $session = $this->session();
        $session->getSegment('digid')->set('resume_link', 'https://example.com/form/');

        (new SessionId($session))->regenerate();

        $this->assertSame('https://example.com/form/', $session->getSegment('digid')->get('resume_link'));
    }

    /** @test */
    public function it_regenerates_the_session_id(): void
    {
        $phpfunc = $this->phpfunc();

        (new SessionId($this->session($phpfunc)))->regenerate();

        $this->assertTrue($phpfunc->regenerated);
    }

    /** @test */
    public function it_fails_when_the_session_cannot_be_started(): void
    {
        $phpfunc = $this->phpfunc(active: false, canStart: false);

        $this->assertFalse((new SessionId($this->session($phpfunc)))->regenerate());
        $this->assertFalse($phpfunc->regenerated);
    }

    private function session(?Phpfunc $phpfunc = null): Session
    {
        return new Session(
            new SegmentFactory(),
            new CsrfTokenFactory(new Randval()),
            $phpfunc ?? $this->phpfunc()
        );
    }

    /**
     * The session functions of PHP, for a session in $_SESSION.
     */
    private function phpfunc(bool $active = true, bool $canStart = true): Phpfunc
    {
        return new class($active, $canStart) extends Phpfunc {
            public bool $regenerated = false;

            public function __construct(public bool $active, private bool $canStart)
            {
            }

            public function __call($func, $args)
            {
                return match ($func) {
                    'function_exists' => true,
                    'session_status' => $this->active ? PHP_SESSION_ACTIVE : PHP_SESSION_NONE,
                    'session_start' => $this->active = $this->canStart,
                    'session_regenerate_id' => $this->regenerated = true,
                    default => parent::__call($func, $args),
                };
            }
        };
    }
}
