<?php

namespace App\Modules\Surveys\Models;

/** A question's text, help and options in a language (translations[lang] = { text, help, options }), else English. */
trait QuestionText
{
    public function textIn(string $language): string
    {
        $value = $language !== 'en' ? ($this->translations[$language]['text'] ?? null) : null;

        return is_string($value) && trim($value) !== '' ? $value : (string) $this->question_text;
    }

    public function helpIn(string $language): ?string
    {
        $value = $language !== 'en' ? ($this->translations[$language]['help'] ?? null) : null;

        return is_string($value) && trim($value) !== '' ? $value : $this->help_text;
    }

    /**
     * The options as the respondent sees them: { value, label }. The value is always the English option, so answers in
     * every language count together; the label is the translation at the same place.
     *
     * @return list<array{value:string,label:string}>
     */
    public function optionsIn(string $language): array
    {
        $base = array_values((array) ($this->options ?? []));
        $translated = $language !== 'en' ? array_values((array) ($this->translations[$language]['options'] ?? [])) : [];
        $out = [];
        foreach ($base as $i => $option) {
            $value = is_array($option) ? (string) ($option['value'] ?? $option['label'] ?? '') : (string) $option;
            $label = isset($translated[$i]) && is_string($translated[$i]) && trim($translated[$i]) !== '' ? $translated[$i] : $value;
            $out[] = ['value' => $value, 'label' => $label];
        }

        return $out;
    }
}
