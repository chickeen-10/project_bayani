<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $curriculumId = DB::table('curricula')->where('code', 'MATATAG')->value('id');
        $gradeId = DB::table('grade_levels')->where('code', 'G8')->value('id');
        $subjects = DB::table('subjects')->whereIn('name', [
            'Filipino',
            'English',
            'Science',
            'Mathematics',
            'Araling Panlipunan',
            'MAPEH',
            'EPP/TLE',
            'GMRC',
        ])->pluck('id', 'name');

        if (!$curriculumId || !$gradeId || $subjects->count() !== 8) {
            throw new RuntimeException('MATATAG Grade 8 mappings require the curriculum, Grade 8, and all eight learning-area subjects.');
        }

        $now = now();
        foreach ($subjects as $subjectId) {
            DB::table('curriculum_subjects')->insertOrIgnore([
                'curriculum_id' => $curriculumId,
                'subject_id' => $subjectId,
                'grade_level_id' => $gradeId,
                'classification' => 'learning area',
                'school_year' => '2026-2027',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('curriculum_subjects')
            ->where('curriculum_id', $curriculumId)
            ->where('grade_level_id', $gradeId)
            ->whereIn('subject_id', $subjects->values())
            ->whereNull('track_id')
            ->whereNull('strand_id')
            ->update([
                'classification' => 'learning area',
                'school_year' => '2026-2027',
                'status' => 'active',
                'updated_at' => $now,
            ]);

        DB::table('subjects')
            ->whereIn('id', $subjects->values())
            ->update(['status' => 'active', 'updated_at' => $now]);
        DB::table('curricula')
            ->where('id', $curriculumId)
            ->update(['status' => 'active', 'updated_at' => $now]);
    }

    public function down(): void
    {
        // Keep verified catalog mappings after deployment; resources may use them.
    }
};
