<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD;

use Aura\Session\Segment;
use Mockery;
use Yard\DigiD\DraftBinding;

class DraftBindingTest extends TestCase
{
    private const SUBMISSION = '{"submitted_values":{"1":"value"},"page_number":2}';

    protected function tearDown(): void
    {
        Mockery::close();
    }

    /** @test */
    public function it_lets_the_session_that_created_the_draft_resume_it(): void
    {
        $binding = new DraftBinding($this->segment());

        $draft = $binding->bind(self::SUBMISSION);

        $this->assertTrue($binding->allows($draft));
    }

    /** @test */
    public function it_keeps_the_submission_data(): void
    {
        $draft = json_decode((new DraftBinding($this->segment()))->bind(self::SUBMISSION), true);

        $this->assertSame(['1' => 'value'], $draft['submitted_values']);
        $this->assertSame(2, $draft['page_number']);
        $this->assertArrayHasKey(DraftBinding::MARKER_KEY, $draft);
    }

    /** @test */
    public function it_does_not_let_another_session_resume_the_draft(): void
    {
        $draft = (new DraftBinding($this->segment()))->bind(self::SUBMISSION);

        $this->assertFalse((new DraftBinding($this->segment()))->allows($draft));
    }

    /** @test */
    public function it_does_not_let_a_session_of_another_visitor_with_a_draft_of_its_own_resume_the_draft(): void
    {
        $draft = (new DraftBinding($this->segment()))->bind(self::SUBMISSION);
        $other = new DraftBinding($this->segment());
        $other->bind(self::SUBMISSION);

        $this->assertFalse($other->allows($draft));
    }

    /** @test */
    public function it_leaves_drafts_without_a_marker_to_gravity_forms(): void
    {
        $binding = new DraftBinding($this->segment());

        $this->assertTrue($binding->allows(self::SUBMISSION));
    }

    /** @test */
    public function it_rejects_a_draft_with_an_invalid_marker(): void
    {
        $binding = new DraftBinding($this->segment());
        $binding->bind(self::SUBMISSION);

        $this->assertFalse($binding->allows(json_encode([DraftBinding::MARKER_KEY => ['not', 'a', 'string']])));
        $this->assertFalse($binding->allows(json_encode([DraftBinding::MARKER_KEY => ''])));
    }

    private function segment(): Segment
    {
        $data = [];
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
