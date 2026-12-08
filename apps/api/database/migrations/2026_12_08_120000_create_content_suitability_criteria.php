<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_suitability_criteria', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 64)->unique();
            $table->string('label', 160);
            $table->string('label_bn', 160)->nullable();
            $table->text('guidance')->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['enabled', 'sort_order'], 'content_suitability_enabled_order_idx');
        });

        $now = now('UTC');
        $defaults = [
            ['violence', 'Violence', 'সহিংসতা'],
            ['frightening_content', 'Frightening content', 'ভীতিকর বিষয়বস্তু'],
            ['strong_language', 'Strong language', 'কঠোর ভাষা'],
            ['sexual_content', 'Sexual content', 'যৌন বিষয়বস্তু'],
            ['nudity', 'Nudity', 'নগ্নতা'],
            ['substance_use', 'Substance use', 'মাদক বা পদার্থের ব্যবহার'],
            ['discrimination', 'Discrimination or hate', 'বৈষম্য বা বিদ্বেষ'],
            ['religious_cultural_sensitivity', 'Religious or cultural sensitivity', 'ধর্মীয় বা সাংস্কৃতিক সংবেদনশীলতা'],
        ];

        DB::table('content_suitability_criteria')->insert(array_map(
            static fn (array $criterion, int $index): array => [
                'id' => (string) Str::uuid7(),
                'code' => $criterion[0],
                'label' => $criterion[1],
                'label_bn' => $criterion[2],
                'guidance' => 'Record observed context for editorial review. This is not a legal age-classification decision.',
                'enabled' => true,
                'sort_order' => ($index + 1) * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $defaults,
            array_keys($defaults),
        ));
    }

    public function down(): void
    {
        if (Schema::hasTable('content_suitability_criteria')) {
            $criteria = DB::table('content_suitability_criteria');
            if ($criteria->count() !== 8 || $criteria->whereNotNull('updated_by')->exists()) {
                throw new RuntimeException('Suitability criteria contain operational changes; preserve them and roll back application code only.');
            }
        }

        Schema::dropIfExists('content_suitability_criteria');
    }
};
