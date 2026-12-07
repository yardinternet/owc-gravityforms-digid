<?php

declare(strict_types=1);

namespace Yard\DigiD;

use Aura\Session\Segment;
use Yard\DigiD\Fields\DigiDLoginField;
use Yard\DigiD\Fields\HiddenField;
use Yard\DigiD\Fields\TextField;
use function Yard\DigiD\Foundation\Helpers\config;
use function Yard\DigiD\Foundation\Helpers\decrypt;
use function Yard\DigiD\Foundation\Helpers\encrypt;
use function Yard\DigiD\Foundation\Helpers\fake_session_bsn;
use function Yard\DigiD\Foundation\Helpers\resolve;

if (! class_exists('\GFForms')) {
    die();
}

class DigiDField extends \GF_Field
{
    /**
     * @var string The field type.
     */
    public $type = 'digid';

    /** @var ?string */
    protected $bsn;

    /** @var Segment */
    protected $session;

    /** @var bool display decrypted BSN value on GF administration pages? */
    protected $shouldDecrypt;

    /**
     * @param array $data
     */
    public function __construct($data = [])
    {
        parent::__construct($data);
        $this->session = resolve('session')->getSegment('digid');
        $this->shouldDecrypt = apply_filters('owc_gravityforms_digid_use_value_bsn_decrypted', false);
    }

    /**
     * Return the field title, for use in the form editor.
     *
     * @return string
     */
    public function get_form_editor_field_title()
    {
        return esc_attr__('DigiD', config('core.text_domain'));
    }

    /**
     * Returns the field button properties for the form editor. The array contains two elements:
     * 'group' => 'standard_fields' // or  'advanced_fields', 'post_fields', 'pricing_fields'
     * 'text'  => 'Button text'
     *
     * Built-in fields don't need to implement this because the buttons are added in sequence in GFFormDetail
     *
     * @return array
     */
    public function get_form_editor_button()
    {
        return [
            'group' => 'advanced_fields',
            'text'  => $this->get_form_editor_field_title(),
        ];
    }

    /**
     * Returns the class names of the settings which should be available on the field in the form editor.
     *
     * @return array
     */
    public function get_form_editor_field_settings()
    {
        return [
            'input_placeholders_setting',
            'rules_setting',
            'conditional_logic_field_setting',
            'rules_setting',
            'description_setting',
            'css_class_setting',
        ];
    }

    /**
     * This field type can be used when configuring conditional logic rules.
     *
     * @return bool
     */
    public function is_conditional_logic_supported(): bool
    {
        return true;
    }

    /**
     * Override this method to perform custom validation logic.
     *
     * Return the result (bool) by setting $this->failed_validation.
     * Return the validation message (string) by setting $this->validation_message.
     *
     * @param string|array $value The field value from get_value_submission().
     * @param array        $form  The Form Object currently being processed.
     *
     * @return void
     */
    public function validate($value, $form)
    {
        // The BSN is never taken from the request: only an active DigiD session counts.
        $bsn = $this->getSessionBsn();

        if (\rgblank($bsn)) {
            $this->failed_validation = true;
            $this->validation_message = empty($this->errorMessage) ? \esc_html__('This field is required.', config('core.text_domain')) : $this->errorMessage;
        }

        return $this;
    }

    /**
     * The submitted value of this field is always derived from the DigiD session.
     * A BSN that is posted in the (hidden) input is ignored, so it cannot be spoofed.
     *
     * @param array<string, mixed> $field_values
     * @param bool                 $get_from_post_global_var
     *
     * @return array<string, string>
     */
    public function get_value_submission($field_values, $get_from_post_global_var = true)
    {
        return [
            $this->id . '.1' => $this->encryptBsn($this->getSessionBsn()),
        ];
    }

    /**
     * Used by Gravity Forms for the required check. Like the submitted value, this depends
     * on the DigiD session only and not on whether the (hidden) input was posted.
     *
     * @param int $form_id
     */
    public function is_value_submission_empty($form_id): bool
    {
        return '' === $this->getSessionBsn();
    }

    /**
     * Return the plain BSN of the active DigiD session, or an empty string when there is none.
     * The session holds the encrypted BSN (see DigiDController), so it is decrypted here.
     */
    protected function getSessionBsn(): string
    {
        $encryptedBsn = (string) $this->session->get('bsn', '');

        return '' === $encryptedBsn ? '' : $this->decryptBsn($encryptedBsn);
    }

    protected function decryptBsn(string $encryptedBsn): string
    {
        return (string) decrypt($encryptedBsn);
    }

    /**
     * Whether an existing entry is being saved from the entry detail page in wp-admin.
     * The page is derived from the query string, so the capability check is what makes this trustworthy.
     */
    protected function isAdminEntryUpdate(): bool
    {
        return \GFCommon::is_entry_detail() && \GFCommon::current_user_can_any('gravityforms_edit_entries');
    }

    protected function encryptBsn(string $bsn): string
    {
        return '' === $bsn ? '' : encrypt($bsn);
    }

    protected function hasCertificates(): bool
    {
        return file_exists(config('digid.certificate.public')) && file_exists(config('digid.certificate.private'));
    }

    /**
     * Return all the fields available.
     *
     * @param array $value
     *
     * @return array
     */
    protected function getFields(array $value): array
    {
        $fakeSession = fake_session_bsn();

        // display missing certificates message when there are no certificates set and we are not using a fake session.
        if (! $this->hasCertificates() && empty($fakeSession)) {
            return [
                (new TextField($this, $value))
                    ->setFieldID(1)
                    ->setFieldName('digid')
                    ->setFieldText(\__('DigiD', config('core.text_domain'))),
            ];
        }

        $bsn = $this->encryptBsn($this->getSessionBsn());

        return [
            (new DigiDLoginField($this, $value, $this->session))
                ->setFieldID(2)
                ->setFieldName('digid')
                ->setFieldText(\__('DigiD', config('core.text_domain'))),
            (new HiddenField($this, $value))
                ->setFieldID(1)
                ->setFieldName('bsn')
                ->setValue($bsn),
        ];
    }

    /**
     * Returns the field inner markup.
     *
     * @param array        $form  The Form Object currently being processed.
     * @param string|array $value The field value. From default/dynamic population, $_POST, or a resumed incomplete submission.
     * @param null|array   $entry Null or the Entry Object currently being edited.
     *
     * @return string
     */
    public function get_field_input($form, $value = '', $entry = null)
    {
        $output = implode(' ', array_map(function ($item) {
            return $item->render();
        }, $this->getFields($value)));

        return "<div class=\"ginput_complex{$this->class_suffix} ginput_container ginput_container_digid\" id=\"input_{$form['id']}_{$this->id}\">
                    {$output}
                <div class=\"gf_clear gf_clear_complex\"></div>
            </div>";
    }

    /**
     * Returns the field markup; including field label, description, validation, and the form editor admin buttons.
     *
     * The {FIELD} placeholder will be replaced in GFFormDisplay::get_field_content with the markup returned by GF_Field::get_field_input().
     *
     * @param string|array $value                The field value. From default/dynamic population, $_POST, or a resumed incomplete submission.
     * @param bool         $force_frontend_label Should the frontend label be displayed in the admin even if an admin label is configured.
     * @param array        $form                 The Form Object currently being processed.
     *
     * @return string
     */
    public function get_field_content($value, $force_frontend_label, $form)
    {
        $field_label = $this->get_field_label($force_frontend_label, $value);

        $validation_message_id = 'validation_message_' . $form['id'] . '_' . $this->id;
        $validation_message = ($this->failed_validation && ! empty($this->validation_message)) ? sprintf("<div id='%s' class='gfield_description validation_message' aria-live='polite'>%s</div>", $validation_message_id, $this->validation_message) : '';

        $is_form_editor = $this->is_form_editor();
        $is_entry_detail = $this->is_entry_detail();
        $is_admin = $is_form_editor || $is_entry_detail;

        $required_div = $is_admin || $this->isRequired ? sprintf("<span class='gfield_required'>%s</span>", $this->isRequired ? '*' : '') : '';

        $admin_buttons = $this->get_admin_buttons();

        $target_input_id = $this->get_first_input_id($form);

        $for_attribute = empty($target_input_id) ? '' : "for='{$target_input_id}'";

        $description = $this->get_description($this->description, 'gfield_description');
        $bsn = $this->session->get('bsn', '');

        if (! empty($bsn)) {
            $description = '';
        }

        if ($this->is_description_above($form)) {
            $clear = $is_admin ? "<div class='gf_clear'></div>" : '';
            $field_content = sprintf("%s<label class='%s' $for_attribute >%s%s</label>%s{FIELD}%s$clear", $admin_buttons, esc_attr($this->get_field_label_class()), esc_html($field_label), $required_div, $description, $validation_message);
        } else {
            $field_content = sprintf("%s<label class='%s' $for_attribute >%s%s</label>{FIELD}%s%s", $admin_buttons, esc_attr($this->get_field_label_class()), esc_html($field_label), $required_div, $description, $validation_message);
        }

        return $field_content;
    }

    /**
     * Format the entry value for display on the entries list page.
     * Return a value that's safe to display on the page.
     */
    public function get_value_save_entry($value, $form, $input_name, $lead_id, $lead)
    {
        if ("input_{$this->id}_1" !== $input_name) {
            return empty($value) ? '' : $value;
        }

        // Editing an entry in wp-admin: keep the stored BSN, the editor has no DigiD session of the citizen.
        if ($this->isAdminEntryUpdate()) {
            return (string) \rgar($lead, $this->id . '.1');
        }

        // The posted value is ignored, the BSN is always taken from the DigiD session.
        $bsn = $this->getSessionBsn();

        return $this->shouldDecrypt ? $bsn : $this->encryptBsn($bsn);
    }

    /**
     * Format the entry value for display on the entries list page.
     * Return a value that's safe to display on the page.
     */
    public function get_value_entry_list($value, $entry, $field_id, $columns, $form)
    {
        if ($this->shouldDecrypt) {
            $decrypted = decrypt($value);
            $value = $decrypted ? zeroise((int) $decrypted, 9) : $value;
        }

        // Escapes value so that it is safe to be displayed on the entry list page
        return esc_html($value);
    }

    /**
     * Returns the scripts to be included for this field type in the form editor.
     *
     * @return string
     */
    public function get_form_editor_inline_script_on_page_render()
    {
        // set the default field label for the field
        $script = sprintf("function SetDefaultValues_%s(field) {
        field.label = '%s';
        field.inputs = [
            new Input(field.id + '.1', '%s'),
        ];
        }", $this->type, $this->get_form_editor_field_title(), 'BSN') . PHP_EOL;

        return $script;
    }

    /**
     * Format the entry value for display on the entry detail page and for the {all_fields} merge tag.
     *
     * Return a value that's safe to display for the context of the given $format.
     *
     * @param string|array $value    The field value.
     * @param string       $currency The entry currency code.
     * @param bool|false   $use_text When processing choice based fields should the choice text be returned instead of the value.
     * @param string       $format   The format requested for the location the merge is being used. Possible values: html, text or url.
     * @param string       $media    The location where the value will be displayed. Possible values: screen or email.
     *
     * @return string
     */
    public function get_value_entry_detail($value, $currency = '', $use_text = false, $format = 'html', $media = 'screen')
    {
        if (is_array($value)) {
            $return = trim(rgget($this->id . '.1', $value));

            if ($this->shouldDecrypt) {
                $decrypted = decrypt($return);
                $return = $decrypted ? zeroise((int) $decrypted, 9) : $return;
            }
        } else {
            $return = '';
        }

        if ('html' === $format) {
            $return = esc_html($return);
        }

        return $return;
    }

    /**
     * Format the entry value before it is used in entry exports and by framework add-ons using GFAddOn::get_field_value().
     */
    public function get_value_export($entry, $input_id = '', $use_text = false, $is_csv = false)
    {
        //Export doesn’t require encoding, but field data may require some manipulation or formatting before it is exported
        return \rgar($entry, $input_id);
    }
}
