<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('materials')->where('attachment_type', 'history_material')->update(['attachment_type' => 'instructional_material']);

        Schema::table('materials', function (Blueprint $table): void {
            $table->string('attachment_type', 30)->default('instructional_material')->change();
        });
    }

    public function down(): void
    {
        DB::table('materials')->where('attachment_type', 'instructional_material')->update(['attachment_type' => 'history_material']);

        Schema::table('materials', function (Blueprint $table): void {
            $table->string('attachment_type', 30)->default('history_material')->change();
        });
    }
};
