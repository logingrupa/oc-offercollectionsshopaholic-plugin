<?php

declare(strict_types=1);

namespace Logingrupa\OfferCollectionsShopaholic\Classes\Helper;

use Illuminate\Support\Facades\Config;
use October\Rain\Support\Facades\Site;
use System\Models\SiteDefinition;

/**
 * Single source of truth for RainLab.Translate base-column locale and enabled storefront locales,
 * handling shops whose primary site is disabled (e.g. .no with disabled lv_LV primary + enabled nb-no).
 */
final class CollectionLocaleResolver
{
    public static function resolveBaseLocale(): string
    {
        $obPrimary = Site::getPrimarySite();
        if ($obPrimary instanceof SiteDefinition) {
            $sLocale = self::extractSiteLocale($obPrimary);
            if ($sLocale !== null) {
                return $sLocale;
            }
        }

        foreach (self::enabledSiteLocales() as $sEnabledLocale) {
            return $sEnabledLocale;
        }

        return self::cleanLocale((string) Config::get('app.locale', 'en')) ?? 'en';
    }

    /**
     * @return list<string>
     */
    public static function enabledSiteLocales(): array
    {
        $arLocales = [];
        foreach (Site::listEnabled() as $obSite) {
            if (! $obSite instanceof SiteDefinition) {
                continue;
            }
            $sLocale = self::extractSiteLocale($obSite);
            if ($sLocale !== null && ! in_array($sLocale, $arLocales, true)) {
                $arLocales[] = $sLocale;
            }
        }

        return $arLocales;
    }

    public static function resolveSiteLocale(?SiteDefinition $obSite): string
    {
        if ($obSite instanceof SiteDefinition) {
            $sLocale = self::extractSiteLocale($obSite);
            if ($sLocale !== null) {
                return $sLocale;
            }
        }

        $obActive = Site::getActiveSite();
        if ($obActive instanceof SiteDefinition) {
            $sLocale = self::extractSiteLocale($obActive);
            if ($sLocale !== null) {
                return $sLocale;
            }
        }

        return self::cleanLocale((string) app()->getLocale()) ?? self::resolveBaseLocale();
    }

    /**
     * Maps site locale codes (e.g. nb_NO, lv_LV, en_US) onto the 5 editorial copy folders.
     */
    public static function normalizeCopyLocale(string $sLocale): string
    {
        $sNormalized = strtolower(str_replace('_', '-', trim($sLocale)));
        if ($sNormalized === 'nb-no' || $sNormalized === 'nb' || $sNormalized === 'no' || str_starts_with($sNormalized, 'nb-')) {
            return 'nb-no';
        }

        foreach (['lv', 'lt', 'ru', 'en'] as $sPrefix) {
            if ($sNormalized === $sPrefix || str_starts_with($sNormalized, $sPrefix.'-')) {
                return $sPrefix;
            }
        }

        return $sNormalized !== '' ? $sNormalized : 'en';
    }

    private static function extractSiteLocale(SiteDefinition $obSite): ?string
    {
        return self::cleanLocale($obSite->hard_locale ?? null)
            ?? self::cleanLocale($obSite->locale ?? null);
    }

    private static function cleanLocale(mixed $mRaw): ?string
    {
        if (! is_string($mRaw)) {
            return null;
        }
        $sTrimmed = trim($mRaw);

        return $sTrimmed !== '' ? $sTrimmed : null;
    }
}
