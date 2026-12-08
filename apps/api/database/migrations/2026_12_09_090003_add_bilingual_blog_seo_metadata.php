<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'seo_title' => ['string', 255],
        'seo_title_bn' => ['string', 255],
        'seo_description' => ['text', null],
        'seo_description_bn' => ['text', null],
    ];

    public function up(): void
    {
        foreach (['blogs', 'admin_cms_blog_revisions'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                foreach (self::COLUMNS as $columnName => [$type, $length]) {
                    if (Schema::hasColumn($tableName, $columnName)) {
                        continue;
                    }

                    if ($type === 'string') {
                        $table->string($columnName, $length)->nullable();
                    } else {
                        $table->text($columnName)->nullable();
                    }
                }
            });
        }
    }

    public function down(): void
    {
        $columnsByTable = [];
        foreach (['blogs', 'admin_cms_blog_revisions'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $present = array_keys(array_filter(self::COLUMNS, static fn (array $definition, string $column): bool => Schema::hasColumn($tableName, $column), ARRAY_FILTER_USE_BOTH));
            if ($present === []) {
                continue;
            }

            if (DB::table($tableName)->where(function ($query) use ($present): void {
                foreach ($present as $column) {
                    $query->orWhereNotNull($column);
                }
            })->exists()) {
                throw new RuntimeException('Blog SEO metadata exists; preserve editorial and publication data.');
            }

            $columnsByTable[$tableName] = $present;
        }

        foreach ($columnsByTable as $tableName => $present) {
            Schema::table($tableName, static function (Blueprint $table) use ($present): void {
                $table->dropColumn($present);
            });
        }
    }
};
