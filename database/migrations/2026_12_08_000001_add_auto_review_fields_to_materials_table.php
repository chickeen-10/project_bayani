<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materials', function (Blueprint $table): void {
            $table->decimal('auto_review_score', 5, 2)->nullable();
            $table->string('auto_review_outcome', 30)->nullable()->index();
            $table->json('auto_review_matched_keywords')->nullable();
            $table->json('auto_review_missing_keywords')->nullable();
            $table->json('auto_review_breakdown')->nullable();
            $table->timestamp('auto_reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('materials', function (Blueprint $table): void {
            $table->dropIndex(['auto_review_outcome']);
            $table->dropColumn([
                'auto_review_score',
                'auto_review_outcome',
                'auto_review_matched_keywords',
                'auto_review_missing_keywords',
                'auto_review_breakdown',
                'auto_reviewed_at',
            ]);
        });
    }
};
