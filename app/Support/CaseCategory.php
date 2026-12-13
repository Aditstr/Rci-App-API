<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Canonical values stored in cases.category, plus the input aliases the
 * frontend already sends. Mirrors the paid case flow mapping.
 */
final class CaseCategory
{
    public const VALUES = [
        'corporate',
        'criminal',
        'family',
        'property',
        'labor',
        'immigration',
        'intellectual_property',
        'tax',
        'general',
    ];

    private const ALIASES = [
        'perdata' => 'general',
        'pidana' => 'criminal',
        'tata_usaha' => 'corporate',
        'tata usaha' => 'corporate',
        'criminal' => 'criminal',
        'general' => 'general',
        'family' => 'family',
        'corporate' => 'corporate',
        'property' => 'property',
        'labor' => 'labor',
        'immigration' => 'immigration',
        'intellectual_property' => 'intellectual_property',
        'tax' => 'tax',
        'hukum pidana' => 'criminal',
        'hukum perdata' => 'general',
        'hukum keluarga' => 'family',
        'keluarga' => 'family',
        'hukum perusahaan' => 'corporate',
        'perusahaan' => 'corporate',
        'korporasi' => 'corporate',
        'hukum properti' => 'property',
        'properti' => 'property',
        'hukum ketenagakerjaan' => 'labor',
        'ketenagakerjaan' => 'labor',
        'hukum imigrasi' => 'immigration',
        'imigrasi' => 'immigration',
        'hukum kekayaan intelektual' => 'intellectual_property',
        'kekayaan intelektual' => 'intellectual_property',
        'hukum pajak' => 'tax',
        'pajak' => 'tax',
        'umum' => 'general',
    ];

    /**
     * @return list<string>
     */
    public static function inputs(): array
    {
        return array_keys(self::ALIASES);
    }

    public static function map(string $category): string
    {
        return self::ALIASES[strtolower(trim($category))] ?? 'general';
    }
}
