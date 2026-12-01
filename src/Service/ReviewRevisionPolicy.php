<?php

declare(strict_types=1);

namespace App\Service;

final class ReviewRevisionPolicy
{
    public const MAX_FIX_HINT = 2000;

    public static function fixHint(string $hint): string
    {
        if (!mb_check_encoding($hint, 'UTF-8')) throw new \InvalidArgumentException('Invalid fix hint.');
        $hint = trim(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $hint));
        if ($hint === '') throw new \InvalidArgumentException('Invalid fix hint.');
        // Any token with a query or fragment delimiter can be a URI reference, even without a path.
        $hint = preg_replace_callback('~[^\s<>"`]+~u', static fn (array $match): string =>
            strpbrk($match[0], '?#') === false ? $match[0] : '<URL>', $hint);
        return mb_substr($hint, 0, self::MAX_FIX_HINT, 'UTF-8');
    }
}
