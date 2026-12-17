<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD;

use Aura\Session\Segment;
use Mockery;
use Yard\DigiD\SessionActivity;

class SessionActivityTest extends TestCase
{
    private const LIFETIME = 300;
    private const NOW = 1700000000;

    private array $data = [];

    private SessionActivity $activity;

    protected function setUp(): void
    {
        $this->data = [];

        $segment = Mockery::mock(Segment::class);
        $segment->shouldReceive('get')->andReturnUsing(fn ($key, $default = null) => $this->data[$key] ?? $default);
        $segment->shouldReceive('set')->andReturnUsing(function ($key, $value) {
            $this->data[$key] = $value;
        });

        $this->activity = new SessionActivity($segment, self::LIFETIME);
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    /** @test */
    public function it_refreshes_an_active_session_with_an_identity(): void
    {
        $this->data = ['bsn' => 'encrypted-bsn', 'lastActivity' => self::NOW - 60];

        $this->assertTrue($this->activity->refresh(self::NOW));
        $this->assertSame(self::NOW, $this->data['lastActivity']);
    }

    /** @test */
    public function it_does_not_refresh_an_expired_session(): void
    {
        $this->data = ['bsn' => 'encrypted-bsn', 'lastActivity' => self::NOW - 3600];

        $this->assertFalse($this->activity->refresh(self::NOW));
        $this->assertSame(self::NOW - 3600, $this->data['lastActivity']);
    }

    /** @test */
    public function it_does_not_refresh_a_session_without_last_activity(): void
    {
        $this->data = ['bsn' => 'encrypted-bsn', 'lastActivity' => ''];

        $this->assertFalse($this->activity->refresh(self::NOW));
        $this->assertSame('', $this->data['lastActivity']);
    }

    /** @test */
    public function it_does_not_refresh_a_session_without_an_identity(): void
    {
        $this->data = ['lastActivity' => self::NOW - 60];

        $this->assertFalse($this->activity->refresh(self::NOW));
        $this->assertSame(self::NOW - 60, $this->data['lastActivity']);
    }

    /** @test */
    public function it_treats_a_session_at_the_end_of_its_lifetime_as_active(): void
    {
        $this->data = ['bsn' => 'encrypted-bsn', 'lastActivity' => self::NOW - self::LIFETIME];

        $this->assertFalse($this->activity->isExpired(self::NOW));
        $this->assertTrue($this->activity->isExpired(self::NOW + 1));
    }
}
