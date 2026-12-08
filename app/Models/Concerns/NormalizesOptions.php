<?php

namespace App\Models\Concerns;

use App\Support\Options;

/**
 * Stores option fields in their one canonical form (config/options.php), whichever screen or older client sent them:
 * an older spelling (alias) is saved as the value. Single values and lists alike. The model declares
 *   protected array $optionFields = ['column' => 'list_key', ...];
 */
trait NormalizesOptions
{
    public function setAttribute($key, $value)
    {
        $list = $this->optionFields[$key] ?? null;
        if ($list !== null) {
            if (is_string($value) && str_starts_with(ltrim($value), '[')) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) $value = $decoded;
            }
            $value = is_array($value) ? Options::normalizeMany($list, $value) : Options::normalize($list, $value);
        }

        return parent::setAttribute($key, $value);
    }
}
