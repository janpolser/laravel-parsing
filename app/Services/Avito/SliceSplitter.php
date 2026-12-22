<?php

namespace App\Services\Avito;

use App\Jobs\Avito\SyncSlice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Ленивое дробление среза, упёршегося в предохранитель страниц.
 *
 * Сначала пробуем дочерние категории, затем дочерние локации. Дочерние
 * срезы создаются только по факту необходимости и не дублируются.
 */
class SliceSplitter
{
    public function split(int $sliceId): int
    {
        $db = DB::connection('avito');
        $slice = $db->table('avito_collection_slices')->where('id', $sliceId)->first();
        if ($slice === null || $slice->state !== 'needs_split') {
            return 0;
        }

        if (is_string($slice->query) && trim($slice->query) !== '') {
            return 0;
        }

        $locationId = (int) $slice->location_id;
        $categoryId = (int) $slice->category_id;
        $children = [];

        if (Schema::connection('avito')->hasTable('avito_categories')) {
            $categoryIds = $db->table('avito_categories')
                ->where('parent_avito_category_id', $categoryId)
                ->where('avito_category_id', '!=', $categoryId)
                ->where('is_active', true)
                ->orderBy('avito_category_id')
                ->pluck('avito_category_id');

            foreach ($categoryIds as $childCategoryId) {
                $children[] = [$locationId, (int) $childCategoryId];
            }
        }

        if ($children === [] && Schema::connection('avito')->hasTable('avito_locations')) {
            $locationIds = $db->table('avito_locations')
                ->where('parent_avito_location_id', $locationId)
                ->where('is_active', true)
                ->whereNotNull('avito_location_id')
                ->where('avito_location_id', '!=', $locationId)
                ->orderBy('avito_location_id')
                ->pluck('avito_location_id');

            foreach ($locationIds as $childLocationId) {
                $children[] = [(int) $childLocationId, $categoryId];
            }
        }

        if ($children === []) {
            Log::warning('Avito slice needs split, но дочерних категорий и локаций нет', ['slice' => $sliceId]);

            return 0;
        }

        $now = now();
        $created = 0;
        foreach ($children as [$childLocationId, $childCategoryId]) {
            $sliceKey = hash('sha256', $childLocationId.':'.$childCategoryId.':');
            $inserted = $db->table('avito_collection_slices')->insertOrIgnore([
                'location_id' => $childLocationId,
                'category_id' => $childCategoryId,
                'query' => null,
                'slice_key' => $sliceKey,
                'state' => 'active',
                'total_count' => 0,
                'main_count' => 0,
                'pages_seen' => 0,
                'next_page' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 0) {
                continue;
            }

            $childId = (int) $db->table('avito_collection_slices')->where('slice_key', $sliceKey)->value('id');
            if ($childId < 1) {
                continue;
            }

            SyncSlice::dispatch($childId, 'bootstrap', 1)->onConnection('avito');
            $created++;
        }

        if ($created > 0) {
            Log::info('Avito slice split', [
                'slice' => $sliceId,
                'children' => $created,
            ]);
        }

        return $created;
    }
}
