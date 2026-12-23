<?php

declare(strict_types=1);

namespace Jengo\Auth\Support;

/**
 * Normalizes email addresses according to the case_insensitive_emails feature.
 */
class EmailNormalizer
{
    /**
     * Trim an email address and lowercase it when case-insensitive emails are enabled.
     */
    public static function normalize(string $email, ?bool $caseInsensitive = null): string
    {
        $email = trim($email);
        $caseInsensitive ??= self::isCaseInsensitive();

        return $caseInsensitive ? strtolower($email) : $email;
    }

    /**
     * Check if case-insensitive emails are enabled.
     */
    public static function isCaseInsensitive(): bool
    {
        return Features::fromConfig()->enabled('case_insensitive_emails');
    }
}
