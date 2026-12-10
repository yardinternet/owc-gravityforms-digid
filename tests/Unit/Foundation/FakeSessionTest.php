<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD\Foundation;

use Tests\Yard\DigiD\TestCase;
use WP_Mock;

use function Yard\DigiD\Foundation\Helpers\fake_session_bsn;

class FakeSessionTest extends TestCase
{
    public function setUp(): void
    {
        WP_Mock::setUp();
        $_ENV['DIGID_FAKE_SESSION'] = '012345678';
    }

    public function tearDown(): void
    {
        unset($_ENV['DIGID_FAKE_SESSION']);
        WP_Mock::tearDown();
    }

    /**
     * @test
     * @dataProvider allowedEnvironments
     */
    public function it_returns_the_fake_bsn_in_a_local_or_development_environment(string $environment): void
    {
        WP_Mock::userFunction('wp_get_environment_type', ['return' => $environment]);

        $this->assertSame('012345678', fake_session_bsn());
    }

    /**
     * @test
     * @dataProvider otherEnvironments
     */
    public function it_ignores_the_fake_bsn_in_any_other_environment(string $environment): void
    {
        WP_Mock::userFunction('wp_get_environment_type', ['return' => $environment]);

        $this->assertSame('', fake_session_bsn());
    }

    /** @test */
    public function it_returns_nothing_when_no_fake_bsn_is_set(): void
    {
        unset($_ENV['DIGID_FAKE_SESSION']);
        WP_Mock::userFunction('wp_get_environment_type', ['return' => 'local']);

        $this->assertSame('', fake_session_bsn());
    }

    public static function allowedEnvironments(): array
    {
        return [['local'], ['development']];
    }

    public static function otherEnvironments(): array
    {
        return [['production'], ['staging']];
    }
}
