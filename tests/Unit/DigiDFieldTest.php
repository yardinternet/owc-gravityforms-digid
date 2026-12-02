<?php

namespace Tests\Yard\DigiD;

use GFCommon;
use WP_Mock;
use Yard\DigiD\DigiDField;

require_once __DIR__ . '/Stubs/GravityForms.php';

class DigiDFieldTest extends TestCase
{
    private const SPOOFED_BSN = '999990019';
    private const SESSION_BSN = '111222333';
    private const ENCRYPTED_SESSION_BSN = 'enc:111222333';

    public function setUp(): void
    {
        WP_Mock::setUp();
        GFCommon::$isEntryDetail = false;
        GFCommon::$canEditEntries = false;
        $_POST = ['input_5_1' => self::SPOOFED_BSN];
    }

    public function tearDown(): void
    {
        WP_Mock::tearDown();
        $_POST = [];
    }

    /** @test */
    public function it_fails_validation_without_a_digid_session_even_when_a_bsn_is_posted(): void
    {
        $field = $this->field('');

        $field->validate([$field->id . '.1' => self::SPOOFED_BSN], []);

        $this->assertTrue($field->failed_validation);
    }

    /** @test */
    public function it_passes_validation_with_a_digid_session(): void
    {
        $field = $this->field(self::ENCRYPTED_SESSION_BSN);

        $field->validate([], []);

        $this->assertNotTrue($field->failed_validation);
    }

    /** @test */
    public function it_takes_the_submitted_value_from_the_session_instead_of_the_request(): void
    {
        $this->assertSame(['5.1' => 'enc:' . self::SESSION_BSN], $this->field(self::ENCRYPTED_SESSION_BSN)->get_value_submission([]));
        $this->assertSame(['5.1' => ''], $this->field('')->get_value_submission([]));
    }

    /** @test */
    public function it_saves_the_session_bsn_and_ignores_the_posted_value(): void
    {
        $this->assertSame('enc:' . self::SESSION_BSN, $this->field(self::ENCRYPTED_SESSION_BSN)->get_value_save_entry(self::SPOOFED_BSN, [], 'input_5_1', 1, []));
        $this->assertSame('', $this->field('')->get_value_save_entry(self::SPOOFED_BSN, [], 'input_5_1', 1, []));
    }

    /** @test */
    public function it_saves_the_plain_session_bsn_when_decrypted_values_are_enabled(): void
    {
        $this->assertSame(self::SESSION_BSN, $this->field(self::ENCRYPTED_SESSION_BSN, true)->get_value_save_entry(self::SPOOFED_BSN, [], 'input_5_1', 1, []));
    }

    /** @test */
    public function it_keeps_the_stored_bsn_when_an_entry_is_edited_in_the_admin(): void
    {
        GFCommon::$isEntryDetail = true;
        GFCommon::$canEditEntries = true;

        $this->assertSame('stored-value', $this->field('')->get_value_save_entry(self::SPOOFED_BSN, [], 'input_5_1', 1, ['5.1' => 'stored-value']));
    }

    /** @test */
    public function it_does_not_keep_a_value_on_the_entry_detail_page_without_the_capability_to_edit_entries(): void
    {
        GFCommon::$isEntryDetail = true;

        $this->assertSame('', $this->field('')->get_value_save_entry(self::SPOOFED_BSN, [], 'input_5_1', 1, ['5.1' => self::SPOOFED_BSN]));
    }

    /** @test */
    public function it_treats_a_session_value_that_cannot_be_decrypted_as_not_logged_in(): void
    {
        $field = $this->field('not-encrypted');

        $field->validate([], []);

        $this->assertTrue($field->failed_validation);
        $this->assertSame('', $field->get_value_save_entry(self::SPOOFED_BSN, [], 'input_5_1', 1, []));
    }

    /** @test */
    public function it_determines_emptiness_for_the_required_check_from_the_session(): void
    {
        $_POST = [];
        $this->assertFalse($this->field(self::ENCRYPTED_SESSION_BSN)->is_value_submission_empty(1));

        $_POST = ['input_5_1' => self::SPOOFED_BSN];
        $this->assertTrue($this->field('')->is_value_submission_empty(1));
    }

    /**
     * @param string $sessionBsn The value in the DigiD session segment, which DigiDController stores encrypted.
     */
    private function field(string $sessionBsn, bool $shouldDecrypt = false): DigiDField
    {
        $session = new class ($sessionBsn) {
            public function __construct(private string $bsn)
            {
            }

            public function get(string $key, $default = null)
            {
                return 'bsn' === $key && '' !== $this->bsn ? $this->bsn : $default;
            }
        };

        $field = new class ($session, $shouldDecrypt) extends DigiDField {
            public function __construct(object $session, bool $shouldDecrypt)
            {
                $this->id = 5;
                $this->errorMessage = 'Log in met DigiD.';
                $this->session = $session;
                $this->shouldDecrypt = $shouldDecrypt;
            }

            protected function encryptBsn(string $bsn): string
            {
                return '' === $bsn ? '' : 'enc:' . $bsn;
            }

            // Models decrypt(): only values that were encrypted with encryptBsn() can be decrypted.
            protected function decryptBsn(string $encryptedBsn): string
            {
                return str_starts_with($encryptedBsn, 'enc:') ? substr($encryptedBsn, 4) : '';
            }
        };

        return $field;
    }
}
