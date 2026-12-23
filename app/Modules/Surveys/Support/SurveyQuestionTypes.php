<?php

namespace App\Modules\Surveys\Support;

use App\Modules\Access\AccessRefused;
use App\Service\Program\RoundMatchScore;
use Illuminate\Support\Facades\Validator;

/**
 * The round question engine's types, used by surveys. The list, the aliases and the labels are read from
 * config('options.question_types'), the same list the round editor offers, never copied. The required check is the
 * engine's own (RoundMatchScore::answerIsProvided). What surveys add is checking a submitted value against its type
 * and options (rounds leave that to the browser), because survey answers are counted and charted.
 */
final class SurveyQuestionTypes
{
    /** Not in surveys: application eligibility, file uploads (Q-17, no virus scanning yet) and drawn signatures */
    public const EXCLUDED = ['knockout', 'file_upload', 'signature'];

    /** Questions that name the person: refused in anonymous surveys */
    public const IDENTIFYING = ['email', 'phone'];

    public const SINGLE_CHOICE = ['multiple_choice', 'dropdown'];

    public const OPTION_TYPES = ['multiple_choice', 'dropdown', 'checkbox', 'ranking'];

    public const NUMBER_TYPES = ['number', 'currency', 'percentage', 'rating', 'linear_scale'];

    public const SCALE_TYPES = ['rating', 'linear_scale'];

    public const TEXT_TYPES = ['short_answer', 'long_text', 'paragraph', 'address', 'email', 'phone', 'url', 'video_link'];

    public const DATE_TYPES = ['date', 'time', 'datetime'];

    public const MAX_OPTIONS = 50;

    public const MAX_TEXT = 5000;

    /** @return list<array{value:string,en:string,sw:string,aliases:array,group:?string}> the types a survey can use */
    public static function all(): array
    {
        $out = [];
        foreach ((array) config('options.question_types', []) as $type) {
            if (! is_array($type) || in_array($type['value'] ?? null, self::EXCLUDED, true)) {
                continue;
            }
            $out[] = [
                'value' => (string) $type['value'],
                'en' => (string) ($type['en'] ?? $type['value']),
                'sw' => (string) ($type['sw'] ?? $type['en'] ?? $type['value']),
                'aliases' => array_values((array) ($type['aliases'] ?? [])),
                'group' => $type['meta']['group'] ?? null,
            ];
        }

        return $out;
    }

    /** The stored name of a type (aliases such as "checkboxes" or "rating_scale" accepted), or null when not usable */
    public static function canonical(?string $type): ?string
    {
        $type = strtolower(trim((string) $type));
        foreach (self::all() as $known) {
            if ($known['value'] === $type || in_array($type, $known['aliases'], true)) {
                return $known['value'];
            }
        }

        return null;
    }

    /** @return array{0:int,1:int} the lowest and highest point of a rating or linear scale ("min:N", "max:N" options) */
    public static function scale(string $type, array $options): array
    {
        $min = $type === 'rating' ? 1 : null;
        $max = null;
        foreach ($options as $option) {
            $option = strtolower(trim((string) (is_array($option) ? ($option['value'] ?? '') : $option)));
            if ($type !== 'rating' && preg_match('/^min:(\d{1,2})$/', $option, $m)) {
                $min = (int) $m[1];
            }
            if (preg_match('/^max:(\d{1,2})$/', $option, $m)) {
                $max = (int) $m[1];
            }
        }

        return [$min ?? 1, $max ?? 5];
    }

    /** @return array{rows:list<string>,columns:list<string>} a matrix question's rows ("row:") and columns ("col:"), as in rounds */
    public static function matrix(array $options): array
    {
        $rows = [];
        $columns = [];
        foreach ($options as $option) {
            $option = (string) (is_array($option) ? ($option['value'] ?? '') : $option);
            if (str_starts_with($option, 'row:')) {
                $rows[] = substr($option, 4);
            } elseif (str_starts_with($option, 'col:')) {
                $columns[] = substr($option, 4);
            }
        }

        return ['rows' => $rows, 'columns' => $columns];
    }

    /** @return list<string> the plain option values (strings) */
    public static function optionValues(array $options): array
    {
        return array_values(array_map(fn ($o) => (string) (is_array($o) ? ($o['value'] ?? $o['label'] ?? '') : $o), $options));
    }

    // ── A question being saved ────────────────────────────────────────────────────────────────────────

    /**
     * Checks and tidies one question (from the builder or the question bank). Throws a 422 naming the field.
     *
     * @return array{question_type:string,question_text:string,help_text:?string,options:?array,translations:?array,is_required:bool}
     */
    public static function prepareQuestion(array $q, string $field = 'question'): array
    {
        $v = Validator::make($q, [
            'question_type' => ['required', 'string', 'max:40'],
            'question_text' => ['required', 'string', 'max:500'],
            'help_text' => ['nullable', 'string', 'max:1000'],
            'options' => ['nullable', 'array', 'max:'.(self::MAX_OPTIONS * 2)],
            'options.*' => ['nullable'],
            'translations' => ['nullable', 'array'],
            'is_required' => ['nullable', 'boolean'],
        ]);
        if ($v->fails()) {
            $errors = [];
            foreach ($v->errors()->messages() as $key => $messages) {
                $errors[$field.'.'.$key] = $messages;
            }
            throw new AccessRefused($v->errors()->first(), 'invalid', 422, ['errors' => $errors]);
        }

        $type = self::canonical($q['question_type']);
        if ($type === null) {
            self::fail($field.'.question_type', 'This question type cannot be used in a survey.');
        }
        $options = self::prepareOptions($type, array_values((array) ($q['options'] ?? [])), $field.'.options');

        $translations = [];
        foreach ((array) ($q['translations'] ?? []) as $language => $t) {
            if (! in_array($language, SurveyLanguages::all(), true) || $language === SurveyLanguages::BASE) {
                self::fail($field.'.translations', 'Translations can be given in: '.implode(', ', array_diff(SurveyLanguages::all(), ['en'])).'.');
            }
            if (! is_array($t)) {
                continue;
            }
            $text = trim((string) ($t['text'] ?? ''));
            $help = trim((string) ($t['help'] ?? ''));
            if (strlen($text) > 1500 || strlen($help) > 3000) {
                self::fail($field.'.translations.'.$language, 'The translation is too long.');
            }
            $entry = array_filter(['text' => $text, 'help' => $help], fn ($s) => $s !== '');
            if (in_array($type, self::OPTION_TYPES, true) && isset($t['options'])) {
                $translated = array_values(array_map(fn ($o) => trim((string) $o), (array) $t['options']));
                if (count($translated) !== count($options ?? [])) {
                    self::fail($field.'.translations.'.$language.'.options', 'Translate every option, in the same order.');
                }
                $entry['options'] = $translated;
            }
            if ($entry) {
                $translations[$language] = $entry;
            }
        }

        return [
            'question_type' => $type,
            'question_text' => trim((string) $q['question_text']),
            'help_text' => isset($q['help_text']) && trim((string) $q['help_text']) !== '' ? trim((string) $q['help_text']) : null,
            'options' => $options,
            'translations' => $translations ?: null,
            'is_required' => filter_var($q['is_required'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private static function prepareOptions(string $type, array $options, string $field): ?array
    {
        $plain = array_map(fn ($o) => trim((string) (is_array($o) ? ($o['value'] ?? $o['label'] ?? '') : $o)), $options);
        $plain = array_values(array_filter($plain, fn ($o) => $o !== ''));

        if (in_array($type, self::OPTION_TYPES, true)) {
            if (count($plain) < 2) {
                self::fail($field, 'Give at least two options.');
            }
            if (count($plain) > self::MAX_OPTIONS) {
                self::fail($field, 'At most '.self::MAX_OPTIONS.' options.');
            }
            if (count(array_unique(array_map('strtolower', $plain))) !== count($plain)) {
                self::fail($field, 'Each option must be different.');
            }
            foreach ($plain as $o) {
                if (strlen($o) > 200) {
                    self::fail($field, 'An option can be at most 200 characters.');
                }
            }

            return $plain;
        }
        if ($type === 'matrix') {
            $m = self::matrix($plain);
            if (count($m['rows']) < 1 || count($m['columns']) < 2) {
                self::fail($field, 'A matrix needs at least one row ("row:...") and two columns ("col:...").');
            }

            return array_merge(array_map(fn ($r) => 'row:'.$r, $m['rows']), array_map(fn ($c) => 'col:'.$c, $m['columns']));
        }
        if (in_array($type, self::SCALE_TYPES, true)) {
            [$min, $max] = self::scale($type, $plain);
            if ($min < 0 || $max > 10 || $min >= $max) {
                self::fail($field, 'A scale runs from 0 or more up to 10 at most, and its lowest point is below its highest.');
            }

            return array_values(array_filter([$type === 'linear_scale' ? 'min:'.$min : null, 'max:'.$max]));
        }
        if ($type === 'location') {
            return $plain ?: null;
        }

        return null;
    }

    // ── An answer being saved ─────────────────────────────────────────────────────────────────────────

    /** Was anything given? The round engine's own rule. */
    public static function provided(string $type, mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        return app(RoundMatchScore::class)->answerIsProvided($type, $value);
    }

    /**
     * The value as it is stored and counted, or a 422 on "answers.{id}". Choice values are the English options.
     */
    public static function normalize(string $type, array $options, mixed $value, string $field): mixed
    {
        $bad = fn (string $message) => self::fail($field, $message);

        switch (true) {
            case in_array($type, self::SINGLE_CHOICE, true):
                if (! is_scalar($value) || ! in_array((string) $value, self::optionValues($options), true)) {
                    $bad('Choose one of the options.');
                }

                return (string) $value;

            case $type === 'checkbox':
                $list = is_array($value) ? array_values(array_unique(array_map(fn ($x) => is_scalar($x) ? (string) $x : '', $value))) : null;
                if ($list === null || array_diff($list, self::optionValues($options))) {
                    $bad('Choose from the options.');
                }

                return $list;

            case $type === 'ranking':
                $list = is_array($value) ? array_values(array_map(fn ($x) => is_scalar($x) ? (string) $x : '', $value)) : null;
                $allowed = self::optionValues($options);
                if ($list === null || count(array_unique($list)) !== count($list) || array_diff($list, $allowed)) {
                    $bad('Put the options in order.');
                }

                return $list;

            case $type === 'yes_no':
                $v = is_string($value) ? strtolower(trim($value)) : $value;
                if (! in_array($v, ['yes', 'no'], true)) {
                    $bad('Answer yes or no.');
                }

                return $v;

            case $type === 'true_false':
                $v = is_bool($value) ? $value : (is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null);
                if ($v === null) {
                    $bad('Answer true or false.');
                }

                return $v;

            case in_array($type, self::SCALE_TYPES, true):
                [$min, $max] = self::scale($type, $options);
                if (! is_numeric($value) || (int) $value != $value || (int) $value < $min || (int) $value > $max) {
                    $bad("Choose a point from {$min} to {$max}.");
                }

                return (int) $value;

            case in_array($type, ['number', 'currency', 'percentage'], true):
                if (! is_numeric($value) || abs((float) $value) > 1e15) {
                    $bad('Enter a number.');
                }
                if ($type === 'percentage' && ((float) $value < 0 || (float) $value > 100)) {
                    $bad('Enter a percentage from 0 to 100.');
                }

                return $value + 0;

            case $type === 'email':
                if (! is_string($value) || ! filter_var(trim($value), FILTER_VALIDATE_EMAIL) || strlen($value) > 200) {
                    $bad('Enter a valid email address.');
                }

                return trim($value);

            case $type === 'phone':
                if (! is_string($value) || ! preg_match('/^\+?[\d\s\-().]{6,30}$/', trim($value))) {
                    $bad('Enter a valid phone number.');
                }

                return trim($value);

            case in_array($type, ['url', 'video_link'], true):
                if (! is_string($value) || strlen($value) > 1000 || ! preg_match('#^https?://#i', trim($value)) || ! filter_var(trim($value), FILTER_VALIDATE_URL)) {
                    $bad('Enter a full link starting with https://.');
                }

                return trim($value);

            case $type === 'date':
                if (! is_string($value) || ! self::validDate($value, 'Y-m-d')) {
                    $bad('Enter a date (YYYY-MM-DD).');
                }

                return $value;

            case $type === 'time':
                if (! is_string($value) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
                    $bad('Enter a time (HH:MM).');
                }

                return $value;

            case $type === 'datetime':
                if (! is_string($value) || strlen($value) > 40 || strtotime($value) === false) {
                    $bad('Enter a date and time.');
                }

                return $value;

            case $type === 'location':
                if (! is_array($value)) {
                    $bad('Enter a location.');
                }
                $out = [];
                foreach (['region', 'country', 'location', 'specific_location'] as $part) {
                    if (isset($value[$part]) && is_scalar($value[$part]) && trim((string) $value[$part]) !== '') {
                        $out[$part] = substr(trim((string) $value[$part]), 0, 200);
                    }
                }

                return $out;

            case $type === 'matrix':
                $m = self::matrix($options);
                if (! is_array($value)) {
                    $bad('Choose one column in each row.');
                }
                $out = [];
                foreach ($value as $row => $column) {
                    if (! in_array((string) $row, $m['rows'], true) || ! is_scalar($column) || ! in_array((string) $column, $m['columns'], true)) {
                        $bad('Choose one column in each row.');
                    }
                    $out[(string) $row] = (string) $column;
                }

                return $out;

            default: // short_answer, long_text, paragraph, address
                if (! is_scalar($value) || strlen((string) $value) > self::MAX_TEXT) {
                    $bad('The answer can be at most '.self::MAX_TEXT.' characters.');
                }

                return trim((string) $value);
        }
    }

    private static function validDate(string $value, string $format): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);

        return $date !== false && $date->format($format) === $value;
    }

    private static function fail(string $field, string $message): void
    {
        throw new AccessRefused($message, 'invalid', 422, ['errors' => [$field => [$message]]]);
    }
}
