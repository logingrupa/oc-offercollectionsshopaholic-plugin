<?php

declare(strict_types=1);

namespace Logingrupa\OfferCollectionsShopaholic\Updates;

use Logingrupa\OfferCollectionsShopaholic\Classes\Helper\CollectionEditorialSeeder;
use October\Rain\Database\Updates\Migration;

/**
 * Seeds localized SEO preview_text and description for all color-family and collection rows
 * idempotently without overwriting existing names, active flags, or human-edited copy.
 */
class SeedCollectionEditorialCopy extends Migration
{
    public function up(): void
    {
        (new CollectionEditorialSeeder())->seed(false, false);
    }

    public function down(): void
    {
        // Safe no-op: never delete editorial collection copy on rollback.
    }
}
