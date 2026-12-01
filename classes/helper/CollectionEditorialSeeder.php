<?php

declare(strict_types=1);

namespace Logingrupa\OfferCollectionsShopaholic\Classes\Helper;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Logingrupa\OfferCollectionsShopaholic\Classes\Item\CollectionItem;
use Logingrupa\OfferCollectionsShopaholic\Classes\Store\CollectionListStore;
use Logingrupa\OfferCollectionsShopaholic\Console\SeedColorCollections;
use Logingrupa\OfferCollectionsShopaholic\Models\Collection;
use Logingrupa\StoreExtender\Classes\Color\ColorFamilyMatcher;
use Throwable;

/**
 * Idempotent multi-locale seeder populating Collection preview_text and description across
 * base columns (primary site locale) and rainlab_translate_attributes (enabled secondary locales)
 * while preserving existing custom names, active state, and human-edited copy.
 */
final class CollectionEditorialSeeder
{
    private const COLLECTIONS_TABLE = 'logingrupa_offercollectionsshopaholic_collections';

    private const TRANSLATIONS_TABLE = 'rainlab_translate_attributes';

    /**
     * @return array{
     *     base_locale: string,
     *     enabled_locales: list<string>,
     *     created: int,
     *     updated_base: int,
     *     updated_translations: int,
     *     skipped: int,
     *     extra_taxonomy_slugs: list<string>,
     *     missing_copy_slugs: list<string>
     * }
     */
    public function seed(bool $bDryRun = false, bool $bForce = false): array
    {
        $sBaseLocale = CollectionLocaleResolver::resolveBaseLocale();
        $arEnabledLocales = CollectionLocaleResolver::enabledSiteLocales();

        $arResult = [
            'base_locale' => $sBaseLocale,
            'enabled_locales' => $arEnabledLocales,
            'created' => 0,
            'updated_base' => 0,
            'updated_translations' => 0,
            'skipped' => 0,
            'extra_taxonomy_slugs' => [],
            'missing_copy_slugs' => [],
        ];

        if (! Schema::hasTable(self::COLLECTIONS_TABLE)) {
            return $arResult;
        }

        $arTargetSlugs = $this->resolveTargetSlugs();
        $arTargetSlugSet = array_flip($arTargetSlugs);

        /** @var array<string, object> $arExistingBySlug */
        $arExistingBySlug = [];
        foreach (DB::table(self::COLLECTIONS_TABLE)->get(['id', 'slug', 'active', 'name', 'preview_text', 'description']) as $obRow) {
            $sRowSlug = trim((string) ($obRow->slug ?? ''));
            if ($sRowSlug === '') {
                continue;
            }
            $arExistingBySlug[$sRowSlug] = $obRow;
            if (! isset($arTargetSlugSet[$sRowSlug])) {
                $arResult['extra_taxonomy_slugs'][] = $sRowSlug;
            }
        }

        $bHasTranslationsTable = Schema::hasTable(self::TRANSLATIONS_TABLE);
        $arSecondaryLocales = array_values(array_filter(
            $arEnabledLocales,
            static fn (string $sLocale): bool => $sLocale !== $sBaseLocale
        ));

        $arTouchedIds = [];

        foreach ($arTargetSlugs as $sSlug) {
            $arBaseCopy = CollectionEditorialCopy::entry($sBaseLocale, $sSlug);
            if ($arBaseCopy === null) {
                $arResult['missing_copy_slugs'][] = $sSlug;

                continue;
            }

            $obExisting = $arExistingBySlug[$sSlug] ?? null;
            $iCollectionId = null;
            $bRowChanged = false;

            if ($obExisting === null) {
                $arResult['created']++;
                if (! $bDryRun) {
                    $obCreated = SeedColorCollections::createCollectionRow($sSlug, $arBaseCopy['name'], true, $sBaseLocale);
                    $iCollectionId = (int) $obCreated->getKey();
                    DB::table(self::COLLECTIONS_TABLE)
                        ->where('id', $iCollectionId)
                        ->update([
                            'preview_text' => $arBaseCopy['preview_text'],
                            'description' => $arBaseCopy['description'],
                        ]);
                    $bRowChanged = true;
                }
            } else {
                $iCollectionId = (int) $obExisting->id;
                $arUpdates = $this->computeBaseUpdates($obExisting, $arBaseCopy, $bForce);
                if ($arUpdates !== []) {
                    $arResult['updated_base']++;
                    $bRowChanged = true;
                    if (! $bDryRun) {
                        DB::table(self::COLLECTIONS_TABLE)
                            ->where('id', $iCollectionId)
                            ->update($arUpdates);
                    }
                }
            }

            if ($bHasTranslationsTable && $arSecondaryLocales !== []) {
                foreach ($arSecondaryLocales as $sLocale) {
                    $arLocaleCopy = CollectionEditorialCopy::entry($sLocale, $sSlug);
                    if ($arLocaleCopy === null) {
                        continue;
                    }

                    $bTranslationChanged = $this->syncSecondaryTranslation(
                        $iCollectionId,
                        $sLocale,
                        $arLocaleCopy,
                        $bDryRun,
                        $bForce
                    );
                    if ($bTranslationChanged) {
                        $arResult['updated_translations']++;
                        $bRowChanged = true;
                    }
                }
            }

            if (! $bRowChanged) {
                $arResult['skipped']++;
            } elseif ($iCollectionId !== null) {
                $arTouchedIds[] = $iCollectionId;
            }
        }

        if (! $bDryRun && $arTouchedIds !== []) {
            $this->clearCollectionCaches($arTouchedIds);
        }

        return $arResult;
    }

    /**
     * @return list<string>
     */
    private function resolveTargetSlugs(): array
    {
        if (class_exists(ColorFamilyMatcher::class)) {
            try {
                $arFamilies = (new ColorFamilyMatcher())->families(ColorFamilyMatcher::LOCALE_DEFAULT);
                if (is_array($arFamilies) && $arFamilies !== []) {
                    return array_values(array_map('strval', array_keys($arFamilies)));
                }
            } catch (Throwable) {
                // Fall back to committed 34-slug list when color taxonomy tables are not yet initialized.
            }
        }

        return CollectionEditorialCopy::allSlugs();
    }

    /**
     * @param  array{name: string, preview_text: string, description: string}  $arBaseCopy
     * @return array<string, string>
     */
    private function computeBaseUpdates(object $obExisting, array $arBaseCopy, bool $bForce): array
    {
        $arUpdates = [];
        $sCurrentPreview = trim((string) ($obExisting->preview_text ?? ''));
        $sCurrentDescription = trim((string) ($obExisting->description ?? ''));

        if ($sCurrentPreview === '' || ($bForce && $sCurrentPreview !== $arBaseCopy['preview_text'])) {
            $arUpdates['preview_text'] = $arBaseCopy['preview_text'];
        }
        if ($sCurrentDescription === '' || ($bForce && $sCurrentDescription !== $arBaseCopy['description'])) {
            $arUpdates['description'] = $arBaseCopy['description'];
        }

        return $arUpdates;
    }

    /**
     * @param  array{name: string, preview_text: string, description: string}  $arCopy
     */
    private function syncSecondaryTranslation(
        ?int $iCollectionId,
        string $sLocale,
        array $arCopy,
        bool $bDryRun,
        bool $bForce
    ): bool {
        if ($iCollectionId === null) {
            // Dry-run of a newly created row would also write this translation row.
            return true;
        }

        $obExisting = DB::table(self::TRANSLATIONS_TABLE)
            ->where('locale', $sLocale)
            ->where('model_type', Collection::class)
            ->where('model_id', (string) $iCollectionId)
            ->first(['id', 'attribute_data']);

        $arData = [];
        if ($obExisting !== null && is_string($obExisting->attribute_data)) {
            $mDecoded = json_decode($obExisting->attribute_data, true);
            if (is_array($mDecoded)) {
                $arData = $mDecoded;
            }
        }

        $arMerged = $arData;
        if (trim((string) ($arMerged['name'] ?? '')) === '') {
            $arMerged['name'] = $arCopy['name'];
        }
        $sCurrPreview = trim((string) ($arMerged['preview_text'] ?? ''));
        if ($sCurrPreview === '' || ($bForce && $sCurrPreview !== $arCopy['preview_text'])) {
            $arMerged['preview_text'] = $arCopy['preview_text'];
        }
        $sCurrDesc = trim((string) ($arMerged['description'] ?? ''));
        if ($sCurrDesc === '' || ($bForce && $sCurrDesc !== $arCopy['description'])) {
            $arMerged['description'] = $arCopy['description'];
        }

        if ($obExisting !== null && $arMerged === $arData) {
            return false;
        }

        if (! $bDryRun) {
            $sEncoded = json_encode($arMerged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($obExisting !== null) {
                DB::table(self::TRANSLATIONS_TABLE)
                    ->where('id', $obExisting->id)
                    ->update(['attribute_data' => $sEncoded]);
            } else {
                DB::table(self::TRANSLATIONS_TABLE)->insert([
                    'locale' => $sLocale,
                    'model_id' => (string) $iCollectionId,
                    'model_type' => Collection::class,
                    'attribute_data' => $sEncoded,
                ]);
            }
        }

        return true;
    }

    /**
     * @param  list<int>  $arTouchedIds
     */
    private function clearCollectionCaches(array $arTouchedIds): void
    {
        foreach ($arTouchedIds as $iCollectionId) {
            if (class_exists(CollectionItem::class)) {
                CollectionItem::clearCache($iCollectionId);
            }
        }

        if (class_exists(CollectionListStore::class)) {
            CollectionListStore::instance()->active->clear();
            CollectionListStore::instance()->sorting->clear();
        }
    }
}
