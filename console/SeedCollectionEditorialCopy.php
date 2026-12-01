<?php

declare(strict_types=1);

namespace Logingrupa\OfferCollectionsShopaholic\Console;

use Illuminate\Console\Command;
use Logingrupa\OfferCollectionsShopaholic\Classes\Helper\CollectionEditorialSeeder;

/**
 * Populates multi-locale Collection editorial preview_text and description idempotently.
 */
class SeedCollectionEditorialCopy extends Command
{
    /** @var string */
    protected $signature = 'offercollections:seed-editorial-copy
        {--dry-run : Report planned writes without modifying the database}
        {--force : Overwrite existing preview_text and description (preserves custom names and active state)}';

    /** @var string */
    protected $description = 'Seed localized SEO preview_text and description for all color-family and collection rows';

    public function handle(): int
    {
        $bDryRun = (bool) $this->option('dry-run');
        $bForce = (bool) $this->option('force');

        $arStats = (new CollectionEditorialSeeder())->seed($bDryRun, $bForce);

        $this->info(sprintf(
            '%s base=%s enabled=[%s] created=%d updated_base=%d updated_translations=%d skipped=%d',
            $bDryRun ? '[DRY RUN]' : '[SEEDED]',
            $arStats['base_locale'],
            implode(', ', $arStats['enabled_locales']),
            $arStats['created'],
            $arStats['updated_base'],
            $arStats['updated_translations'],
            $arStats['skipped']
        ));

        if ($arStats['extra_taxonomy_slugs'] !== []) {
            $this->warn('Extra-taxonomy DB rows left untouched: '.implode(', ', $arStats['extra_taxonomy_slugs']));
        }
        if ($arStats['missing_copy_slugs'] !== []) {
            $this->warn('Taxonomy slugs without editorial copy: '.implode(', ', $arStats['missing_copy_slugs']));
        }

        return self::SUCCESS;
    }
}
