<?php

declare(strict_types=1);

/*
 * This file is part of the Wonolog WordPress plugin.
 *
 * (ɔ) Frugan <dev@frugan.it>
 *
 * This source file is subject to the GNU GPLv3 or later license that is bundled
 * with this source code in the file LICENSE.
 */

namespace WpSpaghetti\Wonolog\Support;

use function WpSpaghetti\Deps\Safe\preg_replace_callback;

/**
 * Helper for handling sensitive data in logs.
 */
class SecurityHelper
{
    /**
     * Get patterns for sensitive data detection.
     *
     * @return array<string>
     */
    public static function getSensitivePatterns(): array
    {
        $default = ['AUTH', 'COOKIE', 'DB_', 'DSN', 'KEY', 'PASS', 'PRIVATE', 'PWD', 'SALT', 'SECRET', 'TOKEN'];
        $filtered = apply_filters('wonolog_sensitive_patterns', $default);

        return \is_array($filtered) ? $filtered : $default;
    }

    /**
     * Recursively remove sensitive keys (nested form fields, session data) and mask
     * sensitive query args inside string values (REQUEST_URI, QUERY_STRING, HTTP_REFERER, ...).
     *
     * @param array<int|string, mixed> $data Data to filter
     *
     * @return array<int|string, mixed> Filtered data
     */
    public static function filterSensitiveData(array $data): array
    {
        $patterns = self::getSensitivePatterns();

        $isSensitive = static fn (int|string $key): bool => array_reduce(
            $patterns,
            static fn ($carry, $pattern): bool => $carry || false !== stripos((string) $key, (string) $pattern),
            false
        );

        // Values are decoded and checked in turn, as they may hold a nested URL (redirect_to=https%3A%2F%2F...).
        // $depth bounds the recursion on crafted input (a=a=a=...).
        $redact = static function (string $value, int $depth = 5) use (&$redact, $isSensitive): string {
            if (0 === $depth) {
                return '[redacted]';
            }

            try {
                return preg_replace_callback(
                    '/(^|[?&])([^=&?#\s]+)=([^&#\s]*)/',
                    static function (array $matches) use (&$redact, $isSensitive, $depth): string {
                        [$match, $separator, $key, $raw] = $matches;

                        if ($isSensitive(rawurldecode($key))) {
                            return $separator.$key.'=[redacted]';
                        }

                        $decoded = rawurldecode($raw);
                        $redacted = $redact($decoded, $depth - 1);

                        if ($redacted === $decoded) {
                            return $match;
                        }

                        return $separator.$key.'='.($decoded === $raw ? $redacted : rawurlencode($redacted));
                    },
                    $value
                );
            } catch (\Exception) {
                return '[redacted]';
            }
        };

        $filter = static function (array $data) use (&$filter, $isSensitive, $redact): array {
            $data = array_filter($data, static fn ($key): bool => !$isSensitive($key), ARRAY_FILTER_USE_KEY);

            foreach ($data as $key => $value) {
                if (\is_array($value)) {
                    $data[$key] = $filter($value);
                } elseif (\is_string($value)) {
                    $data[$key] = $redact($value);
                }
            }

            return $data;
        };

        return $filter($data);
    }
}
