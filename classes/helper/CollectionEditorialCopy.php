<?php

declare(strict_types=1);

namespace Logingrupa\OfferCollectionsShopaholic\Classes\Helper;

/**
 * Loads committed localized editorial copy (name, preview_text, description) for all 34 taxonomy slugs.
 */
final class CollectionEditorialCopy
{
    /** @var array<string, array<string, array{name: string, preview_text: string, description: string}>> */
    private static array $arCache = [];

    /**
     * @return array<string, array{name: string, preview_text: string, description: string}>
     */
    public static function forLocale(string $sLocale): array
    {
        $sKey = CollectionLocaleResolver::normalizeCopyLocale($sLocale);
        if (isset(self::$arCache[$sKey])) {
            return self::$arCache[$sKey];
        }

        $sPath = dirname(__DIR__, 2).'/lang/'.$sKey.'/editorial.php';
        if (! is_file($sPath)) {
            return self::$arCache[$sKey] = [];
        }

        $mLoaded = require $sPath;
        if (! is_array($mLoaded)) {
            return self::$arCache[$sKey] = [];
        }

        $arClean = [];
        foreach ($mLoaded as $sSlug => $arEntry) {
            if (! is_string($sSlug) || ! is_array($arEntry)) {
                continue;
            }
            $sName = trim((string) ($arEntry['name'] ?? ''));
            $sPreview = trim((string) ($arEntry['preview_text'] ?? ''));
            $sDescription = trim((string) ($arEntry['description'] ?? ''));
            if ($sName === '' || $sPreview === '' || $sDescription === '') {
                continue;
            }
            $arClean[$sSlug] = [
                'name' => $sName,
                'preview_text' => $sPreview,
                'description' => $sDescription,
            ];
        }

        return self::$arCache[$sKey] = $arClean;
    }

    /**
     * @return array{name: string, preview_text: string, description: string}|null
     */
    public static function entry(string $sLocale, string $sSlug): ?array
    {
        $arMap = self::forLocale($sLocale);

        return $arMap[$sSlug] ?? null;
    }

    /**
     * @return list<string>
     */
    public static function allSlugs(): array
    {
        return array_keys(self::forLocale('en'));
    }

    public static function clearCache(): void
    {
        self::$arCache = [];
    }
}
