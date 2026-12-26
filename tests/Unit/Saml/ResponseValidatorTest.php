<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD\Saml;

use Aura\Session\Segment;
use Mockery;
use Tests\Yard\DigiD\TestCase;
use Yard\DigiD\AuthnRequests;
use Yard\DigiD\Claim\Attributes;
use Yard\DigiD\ResponseValidator;

class ResponseValidatorTest extends TestCase
{
    private const REQUEST_ID = '_aa4b24a48cf19e66c71ddc810002de8a6c8a9687df';

    /** IssueInstant of the response in SUCCESS.xml. */
    private int $issuedAt;

    private array $data = [];

    private AuthnRequests $requests;

    protected function setUp(): void
    {
        $this->issuedAt = strtotime('2020-03-26T16:20:03Z');
        $this->data = [];

        $segment = Mockery::mock(Segment::class);
        $segment->shouldReceive('get')->andReturnUsing(fn ($key, $default = null) => $this->data[$key] ?? $default);
        $segment->shouldReceive('set')->andReturnUsing(function ($key, $value) {
            $this->data[$key] = $value;
        });

        $this->requests = new AuthnRequests($segment);
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    /** @test */
    public function it_accepts_a_response_to_a_pending_request_of_this_session(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);

        $this->assertNull($this->validate($this->successResponse(), $this->issuedAt + 1));
    }

    /** @test */
    public function it_rejects_a_response_to_a_request_of_another_session(): void
    {
        $this->requests->add('_request_of_this_session', $this->issuedAt - 30);

        $this->assertNotNull($this->validate($this->successResponse(), $this->issuedAt + 1));
    }

    /** @test */
    public function it_rejects_a_response_when_no_login_was_started(): void
    {
        $this->assertNotNull($this->validate($this->successResponse(), $this->issuedAt + 1));
    }

    /** @test */
    public function it_accepts_a_response_only_once(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);

        $this->assertNull($this->validate($this->successResponse(), $this->issuedAt + 1));
        $this->assertNotNull($this->validate($this->successResponse(), $this->issuedAt + 2));
    }

    /** @test */
    public function it_keeps_other_pending_requests_after_a_login(): void
    {
        $this->requests->add('_other_tab', $this->issuedAt - 60);
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);

        $this->assertNull($this->validate($this->successResponse(), $this->issuedAt + 1));
        $this->assertSame(['_other_tab'], array_keys($this->data[AuthnRequests::SESSION_KEY]));
    }

    /** @test */
    public function it_rejects_a_response_to_a_request_that_has_expired(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - AuthnRequests::LIFETIME - 1);

        $this->assertNotNull($this->validate($this->successResponse(), $this->issuedAt + 1));
    }

    /** @test */
    public function it_keeps_only_the_most_recent_pending_requests(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 60);

        for ($i = 0; AuthnRequests::MAX_PENDING > $i; $i++) {
            $this->requests->add('_newer_' . $i, $this->issuedAt - 30);
        }

        $this->assertCount(AuthnRequests::MAX_PENDING, $this->data[AuthnRequests::SESSION_KEY]);
        $this->assertNotNull($this->validate($this->successResponse(), $this->issuedAt + 1));
    }

    /** @test */
    public function it_rejects_an_assertion_that_has_expired(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);

        // NotOnOrAfter is two minutes after IssueInstant; an artifact is kept by DigiD for 15 minutes.
        $this->assertNotNull($this->validate($this->successResponse(), $this->issuedAt + 120 + ResponseValidator::CLOCK_SKEW));
    }

    /** @test */
    public function it_allows_a_small_clock_skew(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);

        $this->assertNull($this->validate($this->successResponse(), $this->issuedAt + 120 + ResponseValidator::CLOCK_SKEW - 1));
    }

    /** @test */
    public function it_rejects_an_assertion_that_is_not_valid_yet(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 300);

        $response = str_replace(
            'NotBefore="2020-03-26T16:18:03Z"',
            'NotBefore="2020-03-26T16:21:05Z"',
            $this->successResponse()
        );

        $this->assertSame('The assertion is not valid yet.', $this->validate($response, $this->issuedAt + 1));
    }

    /** @test */
    public function it_rejects_a_subject_confirmation_for_another_request(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);
        $response = str_replace(
            'Recipient="https://preprod-formulieren.gemeentehw.nl/saml/acs" InResponseTo="' . self::REQUEST_ID . '"',
            'Recipient="https://preprod-formulieren.gemeentehw.nl/saml/acs" InResponseTo="_other"',
            $this->successResponse()
        );

        $this->assertNotNull($this->validate($response, $this->issuedAt + 1));
    }

    /** @test */
    public function it_rejects_an_assertion_without_a_validity_period(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);
        $response = str_replace(
            '<saml:Conditions NotBefore="2020-03-26T16:18:03Z" NotOnOrAfter="2020-03-26T16:22:03Z">',
            '<saml:Conditions>',
            $this->successResponse()
        );

        $this->assertNotNull($this->validate($response, $this->issuedAt + 1));
    }

    /** @test */
    public function it_reads_the_request_id_and_times_from_the_response(): void
    {
        $attributes = new Attributes($this->successResponse());

        $this->assertSame(self::REQUEST_ID, $attributes->inResponseTo());
        $this->assertSame(self::REQUEST_ID, $attributes->subjectConfirmationInResponseTo());
        $this->assertSame($this->issuedAt, $attributes->issueInstant());
        $this->assertSame($this->issuedAt - 120, $attributes->notBefore());
        $this->assertSame($this->issuedAt + 120, $attributes->notOnOrAfter());
        $this->assertSame($this->issuedAt + 120, $attributes->subjectConfirmationNotOnOrAfter());
    }

    /** @test */
    public function it_forgets_pending_requests_on_logout(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);
        $this->requests->clear();

        $this->assertNotNull($this->validate($this->successResponse(), $this->issuedAt + 1));
    }

    /** @test */
    public function it_rejects_relative_time_expressions(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);
        $response = $this->withTimes($this->successResponse(), 'now', 'yesterday', 'tomorrow', 'tomorrow');
        $attributes = new Attributes($response);

        $this->assertNull($attributes->issueInstant());
        $this->assertNull($attributes->notBefore());
        $this->assertNull($attributes->notOnOrAfter());
        $this->assertNull($attributes->subjectConfirmationNotOnOrAfter());
        $this->assertNotNull($this->validate($response, time()));
    }

    /**
     * @test
     * @dataProvider invalidTimes
     */
    public function it_rejects_times_that_are_not_saml_utc_timestamps(string $time): void
    {
        $response = $this->withTimes($this->successResponse(), $time, $time, $time, $time);

        $this->assertNull((new Attributes($response))->issueInstant());
    }

    public static function invalidTimes(): array
    {
        return [
            'invalid date' => ['2020-02-30T16:20:03Z'],
            'invalid time' => ['2020-03-26T25:20:03Z'],
            'time zone offset' => ['2020-03-26T16:20:03+01:00'],
            'no time zone' => ['2020-03-26T16:20:03'],
            'date only' => ['2020-03-26'],
            'trailing text' => ['2020-03-26T16:20:03Z tomorrow'],
            'trailing newline' => ['2020-03-26T16:20:03Z&#10;'],
            'timestamp' => ['@1585239603'],
        ];
    }

    /** @test */
    public function it_accepts_fractional_seconds(): void
    {
        $response = $this->withTimes($this->successResponse(), '2020-03-26T16:20:03.123Z', '2020-03-26T16:18:03.123Z', '2020-03-26T16:22:03.5Z', '2020-03-26T16:22:03.5Z');
        $attributes = new Attributes($response);

        $this->assertSame($this->issuedAt, $attributes->issueInstant());
        $this->assertSame($this->issuedAt + 120, $attributes->notOnOrAfter());
    }

    /**
     * Replace the times of the response and its assertion.
     */
    private function withTimes(string $response, string $issueInstant, string $notBefore, string $notOnOrAfter, string $subjectNotOnOrAfter): string
    {
        return str_replace(
            [
                'ID="_7b51d1df7ae6f7b31cec82fb60d3d4fb4dd8afc3" Version="2.0" IssueInstant="2020-03-26T16:20:03Z"',
                '<saml:Conditions NotBefore="2020-03-26T16:18:03Z" NotOnOrAfter="2020-03-26T16:22:03Z">',
                '<saml:SubjectConfirmationData NotOnOrAfter="2020-03-26T16:22:03Z"',
            ],
            [
                'ID="_7b51d1df7ae6f7b31cec82fb60d3d4fb4dd8afc3" Version="2.0" IssueInstant="' . $issueInstant . '"',
                '<saml:Conditions NotBefore="' . $notBefore . '" NotOnOrAfter="' . $notOnOrAfter . '">',
                '<saml:SubjectConfirmationData NotOnOrAfter="' . $subjectNotOnOrAfter . '"',
            ],
            $response
        );
    }

    private function validate(string $response, int $now): ?string
    {
        return (new ResponseValidator($this->requests))->rejectionReason(new Attributes($response), $now);
    }

    /** @test */
    public function it_reads_the_bsn_from_the_assertion_of_the_response(): void
    {
        $this->assertSame('s00000000:900192756', (new Attributes($this->successResponse()))->bsn()->getNameID());
    }

    /** @test */
    public function it_does_not_read_the_bsn_from_a_nested_assertion(): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);
        $advice = '<saml:Advice><saml:Assertion ID="_advice" Version="2.0" IssueInstant="2019-01-01T00:00:00Z"><saml:Subject><saml:NameID>s00000000:111111110</saml:NameID></saml:Subject></saml:Assertion></saml:Advice>';
        $response = str_replace('<saml:NameID>s00000000:900192756</saml:NameID>', '', $this->successResponse());
        $response = str_replace('<saml:AuthnStatement ', $advice . '<saml:AuthnStatement ', $response);

        $this->assertStringContainsString('111111110', $response);
        $this->assertSame('', (new Attributes($response))->bsn()->getNameID());
        $this->assertSame('The assertion has no single NameID.', $this->validate($response, $this->issuedAt + 1));
    }

    /**
     * @test
     * @dataProvider invalidNameIDs
     */
    public function it_rejects_an_assertion_without_a_single_name_id(string $nameID): void
    {
        $this->requests->add(self::REQUEST_ID, $this->issuedAt - 30);
        $response = str_replace('<saml:NameID>s00000000:900192756</saml:NameID>', $nameID, $this->successResponse());

        $this->assertSame('The assertion has no single NameID.', $this->validate($response, $this->issuedAt + 1));
    }

    public static function invalidNameIDs(): array
    {
        return [
            'missing' => [''],
            'empty' => ['<saml:NameID></saml:NameID>'],
            'whitespace' => ['<saml:NameID> </saml:NameID>'],
            'ambiguous' => ['<saml:NameID>s00000000:900192756</saml:NameID><saml:NameID>s00000000:111111110</saml:NameID>'],
        ];
    }

    private function successResponse(): string
    {
        return file_get_contents(__DIR__ . '/../../Stubs/SUCCESS.xml');
    }
}
