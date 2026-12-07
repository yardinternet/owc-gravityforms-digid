<?php

/**
 * Minimal Gravity Forms stubs, so field classes can be tested without Gravity Forms.
 */

if (! class_exists('GFForms')) {
    class GFForms
    {
    }
}

if (! class_exists('GF_Field')) {
    class GF_Field
    {
        public $id;
        public $formId;
        public $failed_validation;
        public $validation_message;

        public function __construct($data = [])
        {
            foreach ($data as $key => $value) {
                $this->{$key} = $value;
            }
        }

        // Like Gravity Forms, return an empty string for undefined properties.
        public function __get($key)
        {
            return '';
        }
    }
}

if (! class_exists('GFCommon')) {
    class GFCommon
    {
        public static bool $isEntryDetail = false;
        public static bool $canEditEntries = false;

        public static function is_entry_detail()
        {
            return self::$isEntryDetail;
        }

        public static function current_user_can_any($caps)
        {
            return self::$canEditEntries;
        }
    }
}

if (! class_exists('GFFormsModel')) {
    class GFFormsModel
    {
        /**
         * The draft rows by resume token, in the form Gravity Forms returns them.
         *
         * @var array<string, array<string, mixed>>
         */
        public static array $drafts = [];

        public static function get_draft_submission_values($resume_token)
        {
            return self::$drafts[$resume_token] ?? null;
        }
    }
}

if (! function_exists('rgar')) {
    function rgar($array, $name, $default = null)
    {
        return is_array($array) && isset($array[$name]) ? $array[$name] : $default;
    }
}

if (! function_exists('rgget')) {
    function rgget($name, $array = null)
    {
        return rgar($array, $name, '');
    }
}

if (! function_exists('rgblank')) {
    function rgblank($text)
    {
        return empty($text) && ! is_array($text) && strval($text) !== '0';
    }
}
