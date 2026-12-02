<?php

namespace Tests\Yard\DigiD;

use GF_Field;
use WP_Mock;
use Yard\DigiD\GravityForms;

require_once __DIR__ . '/Stubs/GravityForms.php';

class OptionalIDPsTest extends TestCase
{
    private const FAILED = ['is_valid' => false, 'message' => 'Dit veld is verplicht.'];

    public function setUp(): void
    {
        WP_Mock::setUp();
    }

    public function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    /** @test */
    public function it_keeps_the_digid_field_required_when_the_form_has_no_field_of_the_logged_in_idp(): void
    {
        $form = $this->form('digid');

        $this->assertSame(self::FAILED, $this->gravityForms(['eherkenning'])->optionalIDPs(self::FAILED, '', $form, $this->field('digid')));
        $this->assertSame(self::FAILED, $this->gravityForms(['eidas'])->optionalIDPs(self::FAILED, '', $form, $this->field('digid')));
    }

    /** @test */
    public function it_keeps_the_digid_field_required_when_the_other_idp_field_is_not_the_one_logged_in_with(): void
    {
        $form = $this->form('digid', 'eherkenning');

        $this->assertSame(self::FAILED, $this->gravityForms(['eidas'])->optionalIDPs(self::FAILED, '', $form, $this->field('digid')));
    }

    /** @test */
    public function it_makes_the_digid_field_optional_when_logged_in_with_an_idp_whose_field_is_on_the_form(): void
    {
        $expected = ['is_valid' => true, 'message' => ''];

        $this->assertSame($expected, $this->gravityForms(['eherkenning'])->optionalIDPs(self::FAILED, '', $this->form('digid', 'eherkenning'), $this->field('digid')));
        $this->assertSame($expected, $this->gravityForms(['eidas'])->optionalIDPs(self::FAILED, '', $this->form('digid', 'eidas'), $this->field('digid')));
    }

    /** @test */
    public function it_keeps_the_digid_field_required_without_a_session_of_another_idp(): void
    {
        $this->assertSame(self::FAILED, $this->gravityForms([])->optionalIDPs(self::FAILED, '', $this->form('digid', 'eherkenning', 'eidas'), $this->field('digid')));
    }

    /** @test */
    public function it_leaves_the_result_of_other_fields_alone(): void
    {
        $this->assertSame(self::FAILED, $this->gravityForms(['eherkenning'])->optionalIDPs(self::FAILED, '', $this->form('text', 'eherkenning'), $this->field('text')));
    }

    private function form(string ...$types): array
    {
        return ['fields' => array_map(fn (string $type) => $this->field($type), $types)];
    }

    private function field(string $type): GF_Field
    {
        return new GF_Field(['type' => $type]);
    }

    /**
     * @param string[] $loggedInWith The IdPs with an active session, set through the filters of owc/idp-userdata.
     */
    private function gravityForms(array $loggedInWith): GravityForms
    {
        foreach (['eherkenning', 'eidas'] as $idp) {
            $isLoggedIn = in_array($idp, $loggedInWith, true);
            WP_Mock::onFilter('owc_idp_is_logged_in')->with(false, $idp, '')->reply($isLoggedIn);
            WP_Mock::onFilter("owc_{$idp}_is_logged_in")->with($isLoggedIn)->reply($isLoggedIn);
        }

        return new GravityForms();
    }
}
