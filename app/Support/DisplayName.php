<?php

namespace App\Support;

/**
 * Presentation-only display helpers for user names, avatars, and Indonesian status labels.
 * Never alters database values, enums, API contracts, or business logic.
 */
final class DisplayName
{
    /**
     * Clean leading bracketed tags (e.g. "[TAG] Name") and leading punctuation/symbols
     * so greetings and initials always start with valid Unicode letters or digits.
     */
    public static function clean(?string $rawName): string
    {
        $name = trim((string) $rawName);
        if ($name === '') {
            return '';
        }

        // If the name begins with a bracketed prefix followed by a real name, prefer the human name.
        $withoutPrefix = preg_replace('/^\s*\[[^\]]+\]\s*/u', '', $name);
        if (is_string($withoutPrefix) && trim($withoutPrefix) !== '') {
            $name = trim($withoutPrefix);
        }

        // Strip any remaining leading non-letter, non-number characters.
        $cleaned = preg_replace('/^[^\p{L}\p{N}]+/u', '', $name);

        return is_string($cleaned) ? trim($cleaned) : '';
    }

    /**
     * Extract a friendly first name for greetings.
     */
    public static function firstName(?string $rawName, string $fallback = 'Panitia'): string
    {
        $clean = self::clean($rawName);
        if ($clean === '') {
            return $fallback;
        }

        $parts = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        $first = $parts[0] ?? '';
        $first = preg_replace('/[^\p{L}\p{N}\-\']+/u', '', $first) ?? '';

        return $first !== '' ? $first : $fallback;
    }

    /**
     * Extract up to 2 representative Unicode initials. Returns empty string when no valid characters exist.
     */
    public static function initials(?string $rawName): string
    {
        $clean = self::clean($rawName);
        if ($clean === '') {
            return '';
        }

        $words = preg_split('/[\s\p{P}]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($words) || count($words) === 0) {
            return '';
        }

        $firstChar = mb_substr($words[0], 0, 1);
        if (count($words) === 1) {
            return mb_strtoupper($firstChar);
        }

        $secondChar = mb_substr($words[1], 0, 1);

        return mb_strtoupper($firstChar.$secondChar);
    }

    /**
     * Presentation-only Indonesian status labels (database enums remain untouched).
     */
    public static function statusLabel(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'todo' => 'Belum dimulai',
            'in_progress' => 'Sedang dikerjakan',
            'review' => 'Ditinjau',
            'done' => 'Selesai',
            'blocked' => 'Terkendala',
            'pending' => 'Menunggu',
            'approved' => 'Disetujui',
            'rejected' => 'Ditolak',
            default => ucfirst(str_replace('_', ' ', (string) $status)),
        };
    }
}
