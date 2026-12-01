<?php

declare(strict_types=1);

namespace Logingrupa\OfferCollectionsShopaholic\Classes\Event;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Logingrupa\OfferCollectionsShopaholic\Classes\Helper\CollectionLocaleResolver;
use Logingrupa\OfferCollectionsShopaholic\Models\Collection;
use System\Models\SiteDefinition;

/**
 * Zero-coupling string-event bridge attaching localized editorial summary and description
 * onto AgentCommerce's /agent/v1/collections response without overriding localized names,
 * leaking fallback-locale text, or mutating view_count.
 */
class AgentCommerceCollectionBridge
{
    private const COLLECTIONS_TABLE = 'logingrupa_offercollectionsshopaholic_collections';

    private const TRANSLATIONS_TABLE = 'rainlab_translate_attributes';

    /**
     * @param  mixed  $obEvent  untyped: October passes PriorityDispatcher
     */
    public function subscribe($obEvent): void
    {
        $obEvent->listen('agentcommerce.collections.extendList', function ($arSlugs = [], $obSite = null): array {
            return $this->resolveEditorialBySlug(
                is_array($arSlugs) ? $arSlugs : [],
                $obSite instanceof SiteDefinition ? $obSite : null
            );
        });
    }

    /**
     * @param  array<mixed>  $arRawSlugs
     * @return array<string, array{summary?: string, description?: string}>
     */
    public function resolveEditorialBySlug(array $arRawSlugs, ?SiteDefinition $obSite): array
    {
        $arSlugs = array_values(array_unique(array_filter(
            array_map(static fn (mixed $mSlug): string => is_string($mSlug) ? trim($mSlug) : '', $arRawSlugs),
            static fn (string $sSlug): bool => $sSlug !== ''
        )));
        if ($arSlugs === [] || ! Schema::hasTable(self::COLLECTIONS_TABLE)) {
            return [];
        }

        $sLocale = CollectionLocaleResolver::resolveSiteLocale($obSite);
        $sBaseLocale = CollectionLocaleResolver::resolveBaseLocale();

        $obRows = DB::table(self::COLLECTIONS_TABLE)
            ->where('active', true)
            ->whereIn('slug', $arSlugs)
            ->get(['id', 'slug', 'preview_text', 'description']);

        if ($obRows->isEmpty()) {
            return [];
        }

        $arTranslationsById = [];
        if ($sLocale !== $sBaseLocale && Schema::hasTable(self::TRANSLATIONS_TABLE)) {
            $arIds = array_map(static fn (object $obRow): string => (string) $obRow->id, $obRows->all());
            $obTransRows = DB::table(self::TRANSLATIONS_TABLE)
                ->where('model_type', Collection::class)
                ->where('locale', $sLocale)
                ->whereIn('model_id', $arIds)
                ->get(['model_id', 'attribute_data']);

            foreach ($obTransRows as $obTrans) {
                $mDecoded = is_string($obTrans->attribute_data) ? json_decode($obTrans->attribute_data, true) : null;
                if (is_array($mDecoded)) {
                    $arTranslationsById[(string) $obTrans->model_id] = $mDecoded;
                }
            }
        }

        $arResult = [];
        foreach ($obRows as $obRow) {
            $sSlug = (string) $obRow->slug;
            $arSource = $sLocale === $sBaseLocale
                ? [
                    'preview_text' => $obRow->preview_text ?? null,
                    'description' => $obRow->description ?? null,
                ]
                : ($arTranslationsById[(string) $obRow->id] ?? []);

            $arEntry = [];
            $sSummary = self::cleanPlainText($arSource['preview_text'] ?? null);
            $sDescription = self::cleanPlainText($arSource['description'] ?? null);
            if ($sSummary !== null) {
                $arEntry['summary'] = $sSummary;
            }
            if ($sDescription !== null) {
                $arEntry['description'] = $sDescription;
            }
            if ($arEntry !== []) {
                $arResult[$sSlug] = $arEntry;
            }
        }

        return $arResult;
    }

    private static function cleanPlainText(mixed $mRaw): ?string
    {
        if (! is_string($mRaw) || trim($mRaw) === '') {
            return null;
        }

        $sPlain = html_entity_decode(strip_tags($mRaw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $sCollapsed = trim((string) preg_replace('/\s+/u', ' ', $sPlain));

        return $sCollapsed !== '' ? $sCollapsed : null;
    }
}
