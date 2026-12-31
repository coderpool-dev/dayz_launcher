<?php

namespace App\ServerList;

/** Имена серверов приходят с произвольными байтами. Для страниц оставляем только целый UTF-8. */
final class Utf8Text
{
    public static function clean(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
            $value = is_string($converted) ? $converted : '';
        }

        $value = str_replace("\u{FFFD}", '', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $value;
    }
}
