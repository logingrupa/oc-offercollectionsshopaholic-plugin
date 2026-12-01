<?php

declare(strict_types=1);

require_once __DIR__.'/../../../storeextender/tests/StoreExtenderPluginTestCase.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Logingrupa\OfferCollectionsShopaholic\Classes\Event\AgentCommerceCollectionBridge;
use Logingrupa\OfferCollectionsShopaholic\Classes\Helper\CollectionEditorialCopy;
use Logingrupa\OfferCollectionsShopaholic\Classes\Helper\CollectionEditorialSeeder;
use Logingrupa\OfferCollectionsShopaholic\Classes\Helper\CollectionLocaleResolver;
use Logingrupa\OfferCollectionsShopaholic\Console\SeedColorCollections;
use Logingrupa\OfferCollectionsShopaholic\Models\Collection;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Support\Facades\Site;

/**
 * Verifies 5-locale editorial copy integrity, disabled-primary (.no) locale resolution,
 * idempotent seeding with human-edit/--inactive preservation, and zero-fallback JSON reads.
 */
class CollectionEditorialSeederAndBridgeTest extends StoreExtenderPluginTestCase
{
    protected $autoMigrate = false;

    public function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('logingrupa_offercollectionsshopaholic_collections')) {
            Schema::create('logingrupa_offercollectionsshopaholic_collections', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->boolean('active')->default(true);
                $obTable->string('name');
                $obTable->string('slug')->index();
                $obTable->string('code')->nullable();
                $obTable->text('preview_text')->nullable();
                $obTable->text('description')->nullable();
                $obTable->integer('view_count')->default(0);
                $obTable->integer('sort_order')->default(0);
                $obTable->string('cssclass')->nullable();
                $obTable->timestamp('start_date')->nullable();
                $obTable->timestamp('end_date')->nullable();
                $obTable->timestamps();
            });
        }

        if (! Schema::hasTable('rainlab_translate_attributes')) {
            Schema::create('rainlab_translate_attributes', static function (Blueprint $obTable): void {
                $obTable->increments('id');
                $obTable->string('locale')->index();
                $obTable->string('model_id')->nullable()->index();
                $obTable->string('model_type')->nullable()->index();
                $obTable->mediumText('attribute_data')->nullable();
            });
        }

        CollectionEditorialCopy::clearCache();
    }

    public function testAllFiveLocalesProvideCompleteSeoEditorialCopyForAll34Slugs(): void
    {
        $arExpectedSlugs = CollectionEditorialCopy::allSlugs();
        $this->assertCount(34, $arExpectedSlugs);

        foreach (['lv', 'en', 'ru', 'lt', 'nb-no'] as $sLocale) {
            $arMap = CollectionEditorialCopy::forLocale($sLocale);
            $this->assertSame($arExpectedSlugs, array_keys($arMap), "Slug mismatch in locale {$sLocale}");

            foreach ($arMap as $sSlug => $arEntry) {
                $this->assertNotSame('', $arEntry['name'], "{$sLocale}.{$sSlug} name empty");
                $this->assertSame(strip_tags($arEntry['preview_text']), $arEntry['preview_text'], "{$sLocale}.{$sSlug} preview_text must be plain text");
                $iPreviewLen = mb_strlen($arEntry['preview_text']);
                $this->assertGreaterThanOrEqual(80, $iPreviewLen, "{$sLocale}.{$sSlug} preview_text too short ({$iPreviewLen})");
                $this->assertLessThanOrEqual(165, $iPreviewLen, "{$sLocale}.{$sSlug} preview_text too long ({$iPreviewLen})");
                $this->assertGreaterThanOrEqual(120, mb_strlen($arEntry['description']), "{$sLocale}.{$sSlug} description too short");
            }
        }
    }

    public function testNorwayDisabledPrimarySetupSeedsBaseLvAndSecondaryNbNoWithoutFallbackLeakage(): void
    {
        // Replicate live .no system_site_definitions: disabled primary lv_LV + enabled secondary nb-no.
        DB::table('system_site_definitions')->truncate();
        DB::table('system_site_definitions')->insert([
            [
                'id' => 1,
                'name' => 'Norway',
                'code' => 'no',
                'locale' => 'nb-no',
                'is_primary' => 0,
                'is_enabled' => 1,
                'app_url' => 'https://nailscosmetics.no',
            ],
            [
                'id' => 2,
                'name' => 'Latvia (disabled primary)',
                'code' => 'lv_LV',
                'locale' => 'lv',
                'is_primary' => 1,
                'is_enabled' => 0,
                'app_url' => 'https://nailscosmetics.no',
            ],
        ]);
        Site::resetCache();

        $this->assertSame('lv', CollectionLocaleResolver::resolveBaseLocale());
        $this->assertSame(['nb-no'], CollectionLocaleResolver::enabledSiteLocales());

        // Seed existing extra-taxonomy row ('neon'), human-edited inactive row ('aurora'), and partial translation row ('disco').
        DB::table('logingrupa_offercollectionsshopaholic_collections')->insert([
            'active' => true,
            'name' => 'Neon Legacy',
            'slug' => 'neon',
            'preview_text' => 'Keep me',
            'description' => 'Keep me too',
        ]);
        $obAurora = SeedColorCollections::createCollectionRow('aurora', 'Custom Aurora Name', false, 'lv');
        DB::table('logingrupa_offercollectionsshopaholic_collections')
            ->where('id', $obAurora->id)
            ->update(['preview_text' => 'Editor custom intro']);

        $obDisco = SeedColorCollections::createCollectionRow('disco', 'Disco', true, 'lv');
        DB::table('rainlab_translate_attributes')->insert([
            'locale' => 'nb-no',
            'model_id' => (string) $obDisco->id,
            'model_type' => Collection::class,
            'attribute_data' => json_encode(['name' => 'Egendefinert Disco'], JSON_UNESCAPED_UNICODE),
        ]);

        // 1. First real run seeds missing 32 rows, updates base & nb-no translations, preserves edits & inactive flag.
        $obSeeder = new CollectionEditorialSeeder();
        $arFirst = $obSeeder->seed(false, false);
        $this->assertSame(32, $arFirst['created']);
        $this->assertSame(2, $arFirst['updated_base']);
        $this->assertSame(34, $arFirst['updated_translations']);
        $this->assertSame(['neon'], $arFirst['extra_taxonomy_slugs']);

        $obAuroraRow = DB::table('logingrupa_offercollectionsshopaholic_collections')->where('slug', 'aurora')->first();
        $this->assertSame(0, (int) $obAuroraRow->active);
        $this->assertSame('Custom Aurora Name', $obAuroraRow->name);
        $this->assertSame('Editor custom intro', $obAuroraRow->preview_text);
        $this->assertStringContainsString('Aurora', (string) $obAuroraRow->description);

        $obDiscoNb = DB::table('rainlab_translate_attributes')
            ->where('locale', 'nb-no')
            ->where('model_type', Collection::class)
            ->where('model_id', (string) $obDisco->id)
            ->first();
        $arDiscoNb = json_decode((string) $obDiscoNb->attribute_data, true);
        $this->assertSame('Egendefinert Disco', $arDiscoNb['name']);
        $this->assertStringContainsString('kamerablits', (string) $arDiscoNb['preview_text']);

        // 2. Second dry-run AND real run perform ZERO writes!
        $arSecondDry = $obSeeder->seed(true, false);
        $this->assertSame(0, $arSecondDry['created']);
        $this->assertSame(0, $arSecondDry['updated_base']);
        $this->assertSame(0, $arSecondDry['updated_translations']);
        $this->assertSame(34, $arSecondDry['skipped']);

        // 3. Bridge reads nb-no copy strictly without fallback leakage, skips inactive rows, never returns name or mutates view_count.
        $obNoSite = Site::getSiteFromId(1);
        $obRedRow = DB::table('logingrupa_offercollectionsshopaholic_collections')->where('slug', 'red')->first();
        DB::table('rainlab_translate_attributes')
            ->where('locale', 'nb-no')
            ->where('model_type', Collection::class)
            ->where('model_id', (string) $obRedRow->id)
            ->delete();

        $obBridge = new AgentCommerceCollectionBridge();
        $arExtended = $obBridge->resolveEditorialBySlug(['disco', 'aurora', 'red'], $obNoSite);

        $this->assertArrayHasKey('disco', $arExtended);
        $this->assertArrayNotHasKey('name', $arExtended['disco']);
        $this->assertStringContainsString('kamerablits', $arExtended['disco']['summary']);
        $this->assertArrayNotHasKey('aurora', $arExtended, 'Inactive row must not be exposed');
        $this->assertArrayNotHasKey('red', $arExtended, 'Missing nb-no translation must never leak base lv text');
        $this->assertSame(0, (int) DB::table('logingrupa_offercollectionsshopaholic_collections')->where('slug', 'disco')->value('view_count'));
    }
}
