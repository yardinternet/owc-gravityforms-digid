<?php

declare(strict_types=1);

namespace Yard\DigiD\Fields;

use Aura\Session\Segment;
use Yard\DigiD\DigiD;
use Yard\DigiD\DigiDController;
use Yard\DigiD\DraftBinding;
use function Yard\DigiD\Foundation\Helpers\config;
use function Yard\DigiD\Foundation\Helpers\encrypt;
use function Yard\DigiD\Foundation\Helpers\fake_session_bsn;
use function Yard\DigiD\Foundation\Helpers\view;
use Yard\DigiD\Foundation\Plugin;
use Yard\DigiD\Traits\Logger;

class DigiDLoginField extends AbstractField
{
    use Logger;

    /** @var DigiD */
    protected $digid;

    /** @var Segment */
    protected $session;

    /**
     * @param object $field
     * @param array $value
     */
    public function __construct(object $field, array $value, Segment $session)
    {
        parent::__construct($field, $value);
        $this->session = $session;
    }

    /**
     * Render the input.
     *
     * @return string
     */
    public function render(): string
    {
        if ($this->is_admin || ! \rgar($this->getInput(), 'isHidden')) {
            if (! \is_admin()) {
                $bsn = $this->session->get('bsn', '');

                if (! empty($bsn)) {
                    $bsn = encrypt($bsn);
                }

                if (! empty($bsn)) {
                    return view('digid/loggedin.php');
                }

                $this->session->set('resume_link', $this->getResumeLink());

                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // The resume link holds the token of the draft, so it is left out of the log.
                    $this->logInfo(message: 'Set resume_link', context: [
                        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                    ]);
                }
            }

            return "{$this->getSpanField()}
                        {$this->getLabelField()}
                        {$this->getInputField()}
                    </span>";
        }

        return '';
    }

    /**
     * Get the resume link.
     *
     * @return string
     */
    protected function getResumeLink(): string
    {
        // If form is not yet created.
        if (1 > $this->field->formId) {
            return '';
        }

        if (\is_admin()) {
            return '';
        }

        $preSave = function ($submission_json, $resume_token, $form) {
            $submissionData = \json_decode($submission_json);
            $submissionData->page_number = \GFFormDisplay::get_current_page($this->field->formId);
            $submission_json = \json_encode($submissionData);

            // Only this session may resume the draft with its token.
            return (new DraftBinding($this->session))->bind((string) $submission_json);
        };

        add_filter('gform_incomplete_submission_pre_save', $preSave, 10, 3);

        $resume = \GFAPI::submit_form(
            $this->field->formId,
            [
                'gf_submitting_' . $this->field->formId => true,
                'saved_for_later' => true,
                'gform_save' => true,
            ]
        );

        // Only the draft created here is bound, not one the visitor saves later.
        remove_filter('gform_incomplete_submission_pre_save', $preSave, 10);

        $resumeToken = $resume['resume_token'] ?? null;

        return \add_query_arg('gf_token', $resumeToken, \GFFormsModel::get_current_page_url(true));
    }

    /**
     * Get the structured label of the field.
     *
     * @return string
     */
    protected function getLabelField(): string
    {
        return '';
    }

    /**
     * Get the structured input.
     *
     * @return string
     */
    protected function getInputField(): string
    {
        $fakeSession = fake_session_bsn();

        if (empty($fakeSession)) {
            $link = \is_admin() ? '' : DigiDController::getAuthNRequestURL();
        } else {
            $link = '/digid/fake_login';
        }

        return view('digid/digidField.php', [
            'error' => $this->session->getFlash('error'),
            'logo' => Plugin::getInstance()->resourceUrl('logo-digid.png', 'img'),
            'link' => $link,
            'title' => $this->getFieldTitle(),
            'subtitle' => $this->getFieldSubTitle(),
        ]);
    }

    /**
     * Get the input field display title.
     *
     * @return string
     */
    public static function getFieldTitle(): string
    {
        return apply_filters('owc_gravityforms_digid_field_display_title', __('Login to', config('core.text_domain')));
    }

    /**
     * Get the input field display subtitle.
     *
     * @return string
     */
    public static function getFieldSubTitle(): string
    {
        return apply_filters('owc_gravityforms_digid_field_display_subtitle', get_bloginfo('name'));
    }
}
