<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD;

use Aura\Session\Segment;
use GFFormsModel;
use Mockery;
use WP_Mock;
use Yard\DigiD\DraftBinding;
use Yard\DigiD\GravityForms;

require_once __DIR__ . '/Stubs/GravityForms.php';

class GravityFormsDraftTokenTest extends TestCase
{
    private const SUBMISSION = '{"submitted_values":{"1":"value"},"page_number":2}';

    private const TOKEN = 'resume-token-of-the-draft';

    private array $get = [];

    private array $request = [];

    protected function setUp(): void
    {
        WP_Mock::setUp();
        WP_Mock::passthruFunction('wp_unslash');
        WP_Mock::passthruFunction('sanitize_text_field');

        $this->get = $_GET;
        $this->request = $_REQUEST;
        GFFormsModel::$drafts = [];
    }

    protected function tearDown(): void
    {
        $_GET = $this->get;
        $_REQUEST = $this->request;
        GFFormsModel::$drafts = [];

        Mockery::close();
        WP_Mock::tearDown();
    }

    /** @test */
    public function it_ignores_the_token_of_a_draft_created_by_another_session(): void
    {
        $this->storeDraft((new DraftBinding($this->segment()))->bind(self::SUBMISSION));
        $this->requestToken();

        $this->gravityForms(new DraftBinding($this->segment()))->ignoreDraftTokenOfOtherSession();

        $this->assertArrayNotHasKey('gf_token', $_GET);
        $this->assertArrayNotHasKey('gf_token', $_REQUEST);
    }

    /** @test */
    public function it_keeps_the_token_of_a_draft_created_by_this_session(): void
    {
        $binding = new DraftBinding($this->segment());
        $this->storeDraft($binding->bind(self::SUBMISSION));
        $this->requestToken();

        $this->gravityForms($binding)->ignoreDraftTokenOfOtherSession();

        $this->assertSame(self::TOKEN, $_GET['gf_token']);
        $this->assertSame(self::TOKEN, $_REQUEST['gf_token']);
    }

    /** @test */
    public function it_keeps_the_token_of_a_draft_without_a_marker(): void
    {
        $this->storeDraft(self::SUBMISSION);
        $this->requestToken();

        $this->gravityForms(new DraftBinding($this->segment()))->ignoreDraftTokenOfOtherSession();

        $this->assertSame(self::TOKEN, $_GET['gf_token']);
    }

    /** @test */
    public function it_keeps_a_token_without_a_draft(): void
    {
        $this->requestToken();

        $this->gravityForms(new DraftBinding($this->segment()))->ignoreDraftTokenOfOtherSession();

        $this->assertSame(self::TOKEN, $_GET['gf_token']);
    }

    /**
     * Store the draft as GFFormsModel::get_draft_submission_values() returns it: the
     * database row, with the submission as a JSON string.
     */
    private function storeDraft(string $submissionJson): void
    {
        GFFormsModel::$drafts[self::TOKEN] = [
            'date_created' => '2026-12-07 10:00:00',
            'form_id' => '1',
            'submission' => $submissionJson,
            'source_url' => 'https://example.com/form/',
        ];
    }

    private function requestToken(): void
    {
        $_GET['gf_token'] = self::TOKEN;
        $_REQUEST['gf_token'] = self::TOKEN;
    }

    private function gravityForms(DraftBinding $binding): GravityForms
    {
        return new class($binding) extends GravityForms {
            public function __construct(private DraftBinding $binding)
            {
            }

            protected function draftBinding(): DraftBinding
            {
                return $this->binding;
            }
        };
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
