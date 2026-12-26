<?php

declare(strict_types=1);

namespace Yard\DigiD;

use GF_Fields;
use GFFormDisplay;
use OWC\IdpUserData\eHerkenningSession;
use OWC\IdpUserData\eIDASSession;

use function Yard\DigiD\Foundation\Helpers\encrypt;
use function Yard\DigiD\Foundation\Helpers\resolve;
use function Yard\DigiD\Foundation\Helpers\view;

class GravityForms
{
    /**
     * Register Field
     */
    public function registerField(): void
    {
        GF_Fields::register(new DigiDField);
    }

    /**
     * Ignore the draft token of a draft of this plugin that was created by another session, so
     * Gravity Forms does not resume that draft. Gravity Forms takes the token from the URL to resume
     * the draft, and from a POST to overwrite the draft (Save and Continue) or to send its resume link.
     *
     * @since NEXT
     */
    public function ignoreDraftTokenOfOtherSession(): void
    {
        $token = $_GET['gf_token'] ?? null;

        if (is_string($token) && $this->isDraftOfOtherSession(sanitize_text_field(wp_unslash($token)))) {
            unset($_GET['gf_token'], $_REQUEST['gf_token']);
        }

        $token = $_POST['gform_resume_token'] ?? null;

        // Gravity Forms reads the posted token with sanitize_key().
        if (is_string($token) && $this->isDraftOfOtherSession(sanitize_key($token))) {
            unset($_POST['gform_resume_token'], $_REQUEST['gform_resume_token']);
        }
    }

    /**
     * Whether the token belongs to a draft of this plugin that was created by another session.
     *
     * @since NEXT
     */
    protected function isDraftOfOtherSession(string $token): bool
    {
        if ('' === $token || ! class_exists('GFFormsModel')) {
            return false;
        }

        $draft = \GFFormsModel::get_draft_submission_values($token);

        if (! is_array($draft) || ! is_string($draft['submission'] ?? null)) {
            return false;
        }

        return ! $this->draftBinding()->allows($draft['submission']);
    }

    /**
     * @since NEXT
     */
    protected function draftBinding(): DraftBinding
    {
        return new DraftBinding(resolve('session')->getSegment('digid'));
    }

    /**
     * Clears session on first render.
     */
    public function clearFormOnFirstRender(mixed $form): mixed
    {
        if (! is_array($form)) {
            return $form;
        }

        if (! count(array_filter($form['fields'], function ($item) {
            return is_a($item, DigiDField::class);
        }))) {
            return $form;
        }

        if ($this->hasToken()) {
            return $form;
        }

        return $form;
    }

    public function clearFormAfterSubmission(array $entry, array $form): void
    {
        if (! count(array_filter($form['fields'], function ($item) {
            return is_a($item, DigiDField::class);
        }))) {
            return;
        }
    }

    /**
     * Remove the submit button and auto submit the form when the form only consists of a single DigiD field.
     */
    public function handleSubmitIfLoginOnlyForm(string $button, array $form): string
    {
        $specificFieldType = 'digid';
        $isSpecificFieldPresent = false;

        // Count the number of visible fields in the form
        $visibleFieldsCount = 0;

        foreach ($form['fields'] as $field) {
            // Count only visible fields
            if (! $field->isHidden && 'honeypot' !== $field->type) {
                $visibleFieldsCount++;
            }

            // Check if the current field's label matches the specific field label
            if ($field->type == $specificFieldType && ! $field->isHidden) {
                $isSpecificFieldPresent = true;
            }
        }

        // If the specific field is present, and it's the only visible field, hide the submit button
        if ($isSpecificFieldPresent && 1 == $visibleFieldsCount) {
            $bsn = resolve('session')->getSegment('digid')->get('bsn', '');

            if (! empty($bsn)) {
                $inputValues = [];
                $inputValues['input_1_1'] = $bsn;

                $result = \GFAPI::submit_form($field->formId, $inputValues);

                if (isset($result['confirmation_redirect'])) {
                    $redirectUrl = $result['confirmation_redirect'];
                    wp_safe_redirect($redirectUrl);
                }
            }

            return '';
        }

        // Otherwise, return the original submit button
        return $button;
    }

    /**
     * Prepend custom div element for countdown
     */
    public function addCountDownHTML(string $form_tag, array $form): string
    {
        $bsn = resolve('session')->getSegment('digid')->get('bsn', '');

        if (! empty($bsn)) {
            $bsn = encrypt($bsn);
        }

        $logout = '';

        if (! empty($bsn)) {
            $logout = view('digid/logout.php', [
                'logoutLink' => DigiDController::logoutUrl(),
            ]);
        }

        return $logout . $form_tag;
    }

    /**
     * When multiple IDPs (Identity Providers) are on the same form, the other one is optional.
     *
     * The DigiD field only becomes optional when the visitor is logged in with another IdP
     * whose field is on this form as well, so the form is still submitted with an identity it asks for.
     */
    public function optionalIDPs(array $result, $value, array $form, \GF_Field $field): array
    {
        if ('digid' !== $field->type) {
            return $result;
        }

        foreach (['eherkenning', 'eidas'] as $idp) {
            if ($this->isLoggedInWith($idp) && $this->formContainsFieldType($form, $idp)) {
                $result['is_valid'] = true;
                $result['message'] = '';

                break;
            }
        }

        return $result;
    }

    protected function formContainsFieldType(array $form, string $type): bool
    {
        foreach ($form['fields'] ?? [] as $formField) {
            if ($type === $formField->type) {
                return true;
            }
        }

        return false;
    }

    protected function isLoggedInWith(string $idp): bool
    {
        return match ($idp) {
            'eherkenning' => eHerkenningSession::isLoggedIn(),
            'eidas' => eIDASSession::isLoggedIn(),
            default => false,
        };
    }

    protected function hasToken(): bool
    {
        return isset($_REQUEST['gf_token']) && (! empty($_REQUEST['gf_token']));
    }

    protected function isFormPaginated(array $form): bool
    {
        if (! isset($form['pagination']['pages'])) {
            return false;
        }
        if (is_null($form['pagination']['pages'])) {
            return false;
        }

        return (1 >= count($form['pagination']['pages']));
    }

    protected function isFirstPaginatedView(array $form): bool
    {
        return (($this->getCurrentPage($form) === $this->getSourcePage($form))
            && $this->isFirstPage($form));
    }

    protected function getSourcePage(array $form): int
    {
        return (int) GFFormDisplay::get_source_page($form['id']);
    }

    protected function getCurrentPage(array $form): int
    {
        return (int) GFFormDisplay::get_current_page($form['id']);
    }

    protected function isFirstPage(array $form): bool
    {
        return (1 === GFFormDisplay::get_current_page($form['id']));
    }

    protected function isLastPage(array $form): bool
    {
        $pageNumber = GFFormDisplay::get_current_page($form['id']);
        $lastPage = count($form['pagination']['pages']);

        return $pageNumber >= $lastPage;
    }
}
