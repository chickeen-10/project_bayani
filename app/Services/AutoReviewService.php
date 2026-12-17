<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Material;
use App\Models\SystemSetting;
use App\Models\User;
use App\Notifications\MaterialWorkflowNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AutoReviewService
{
    public const WEIGHTS = [
        'curriculum_alignment' => 15,
        'subject_grade_alignment' => 25,
        'keyword_coverage' => 25,
        'instructional_structure' => 15,
        'metadata_completeness' => 15,
        'readable_text' => 5,
    ];

    public const WEIGHT_LABELS = [
        'curriculum_alignment' => 'Curriculum alignment',
        'subject_grade_alignment' => 'Subject and grade alignment',
        'keyword_coverage' => 'Keyword and topic coverage',
        'instructional_structure' => 'Instructional structure',
        'metadata_completeness' => 'Metadata completeness',
        'readable_text' => 'Readable file text',
    ];

    private const STRUCTURE_TERMS = [
        'learning objectives', 'learning objective', 'competencies', 'competency',
        'learning outcomes', 'learning outcome', 'materials needed', 'learning materials',
        'procedure', 'learning activities', 'activities', 'assessment', 'evaluation',
        'reflection', 'references', 'lesson proper', 'module', 'introduction',
    ];

    public function __construct(private readonly MaterialTextExtractor $extractor) {}

    public function settings(): array
    {
        $saved = SystemSetting::query()
            ->whereIn('key', ['auto_review_approval_threshold', 'auto_review_rejection_threshold', 'auto_review_reject_enabled', 'auto_review_weights', 'auto_review_keywords'])
            ->pluck('value', 'key');

        $weights = json_decode((string) $saved->get('auto_review_weights'), true);
        $validWeightKeys = is_array($weights)
            && count($weights) === count(self::WEIGHTS)
            && array_diff(array_keys($weights), array_keys(self::WEIGHTS)) === []
            && array_diff(array_keys(self::WEIGHTS), array_keys($weights)) === [];

        return [
            'approval_threshold' => (int) ($saved->get('auto_review_approval_threshold') ?? 80),
            'rejection_threshold' => (int) ($saved->get('auto_review_rejection_threshold') ?? 40),
            'auto_reject_enabled' => ($saved->get('auto_review_reject_enabled') ?? '1') === '1',
            'weights' => $validWeightKeys ? array_replace(self::WEIGHTS, $weights) : self::WEIGHTS,
            'keywords' => (string) ($saved->get('auto_review_keywords') ?? ''),
            'weight_labels' => self::WEIGHT_LABELS,
        ];
    }

    public function saveSettings(array $values): void
    {
        $settings = [
            'auto_review_approval_threshold' => (string) $values['approval_threshold'],
            'auto_review_rejection_threshold' => (string) $values['rejection_threshold'],
            'auto_review_reject_enabled' => $values['auto_reject_enabled'] ? '1' : '0',
            'auto_review_weights' => json_encode($values['weights'], JSON_THROW_ON_ERROR),
            'auto_review_keywords' => trim($values['keywords'] ?? ''),
        ];

        foreach ($settings as $key => $value) {
            SystemSetting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'type' => $key === 'auto_review_weights' ? 'json' : 'string']);
        }
    }

    public function history(Material $material): array
    {
        return ActivityLog::query()
            ->where('subject_type', Material::class)
            ->where('subject_id', $material->id)
            ->whereIn('action', ['material.auto_approved', 'material.manual_queue', 'material.auto_rejected'])
            ->latest('created_at')
            ->get()
            ->map(fn (ActivityLog $log): array => [
                'outcome' => $log->details['outcome'] ?? str_replace('material.', '', $log->action),
                'score' => $log->details['score'] ?? null,
                'reason' => $log->details['reason'] ?? '',
                'created_at' => $log->created_at,
            ])
            ->all();
    }

    public function process(Material $material): ?array
    {
        $material->loadMissing(['curriculum', 'subjects', 'gradeLevels', 'attachments']);
        if (!$this->isEligible($material)) {
            return null;
        }

        $configuration = $this->settings();
        $fileText = [];
        $extractionNotes = [];
        $hasReadableText = false;
        foreach ($material->attachments as $attachment) {
            $disk = in_array($attachment->storage_disk, ['binaaklatan_uploads', 'local'], true) ? $attachment->storage_disk : 'binaaklatan_uploads';
            $storage = Storage::disk($disk);
            if (!$storage->exists($attachment->stored_path)) {
                $extractionNotes[] = $attachment->original_filename.': file unavailable for text extraction.';
                continue;
            }

            $result = $this->extractor->extract(
                $storage->path($attachment->stored_path),
                $attachment->original_filename,
                (int) $material->id,
            );
            if ($result['readable']) {
                $hasReadableText = true;
                $fileText[] = $result['text'];
            }
            if ($result['reason']) {
                $extractionNotes[] = $attachment->original_filename.': '.$result['reason'];
            }
        }

        $text = mb_substr(implode("\n", $fileText), 0, 500_000);
        $assessment = $this->assess($material, $text, $configuration);
        $assessment['extraction_notes'] = array_values(array_unique($extractionNotes));
        $assessment['thresholds'] = [
            'approval' => $configuration['approval_threshold'],
            'rejection' => $configuration['rejection_threshold'],
            'auto_reject_enabled' => $configuration['auto_reject_enabled'],
        ];

        $score = $assessment['score'];
        $outcome = !$hasReadableText
            ? 'manual_queue'
            : ($score >= $configuration['approval_threshold']
                ? 'auto_approved'
                : ($configuration['auto_reject_enabled'] && $score < $configuration['rejection_threshold'] ? 'auto_rejected' : 'manual_queue'));
        $status = match ($outcome) {
            'auto_approved' => 'Approved',
            'auto_rejected' => 'Rejected',
            default => 'Pending',
        };
        $reason = $this->decisionReason($outcome, $score, $assessment, $configuration);
        $reviewedAt = now();

        DB::transaction(function () use ($material, $assessment, $outcome, $status, $reason, $reviewedAt): void {
            $locked = Material::query()->whereKey($material->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'status' => $status,
                'published_at' => $status === 'Approved' ? $reviewedAt : null,
                'auto_review_score' => $assessment['score'],
                'auto_review_outcome' => $outcome,
                'auto_review_matched_keywords' => $assessment['matched_keywords'],
                'auto_review_missing_keywords' => $assessment['missing_keywords'],
                'auto_review_breakdown' => $assessment['breakdown'],
                'auto_reviewed_at' => $reviewedAt,
            ]);
            ActivityLog::query()->create([
                'action' => 'material.'.$outcome,
                'subject_type' => Material::class,
                'subject_id' => $locked->id,
                'details' => [
                    'material_id' => $locked->id,
                    'material_title' => $locked->title,
                    'outcome' => $outcome,
                    'status' => $status,
                    'score' => $assessment['score'],
                    'thresholds' => $assessment['thresholds'],
                    'matched_keywords' => $assessment['matched_keywords'],
                    'missing_keywords' => $assessment['missing_keywords'],
                    'breakdown' => $assessment['breakdown'],
                    'extraction_notes' => $assessment['extraction_notes'],
                    'reason' => $reason,
                    'reviewed_at' => $reviewedAt->toISOString(),
                ],
            ]);
        });

        $fresh = $material->fresh();
        if (in_array($outcome, ['auto_approved', 'auto_rejected'], true)) {
            $action = $outcome === 'auto_approved' ? 'approved' : 'auto_rejected';
            $fresh->contributor->notify(new MaterialWorkflowNotification($action, $fresh->id, $fresh->title, $reason));
        } else {
            User::query()->where('role', 'admin')->where('status', 'active')->each(
                fn (User $admin) => $admin->notify(new MaterialWorkflowNotification('submitted', $fresh->id, $fresh->title, $reason))
            );
        }

        return [...$assessment, 'outcome' => $outcome, 'status' => $status, 'reason' => $reason];
    }

    private function isEligible(Material $material): bool
    {
        if (
            $material->attachment_type !== Material::TYPE_INSTRUCTIONAL_MATERIAL
            || !$material->curriculum_id
            || $material->subjects->isEmpty()
            || $material->gradeLevels->isEmpty()
            || $material->attachments->isEmpty()
            || $material->curriculum?->status !== 'active'
            || $material->subjects->contains(fn ($subject): bool => $subject->status !== 'active')
            || $material->gradeLevels->contains(fn ($grade): bool => !in_array($grade->stage, ['junior_high', 'senior_high'], true))
        ) {
            return false;
        }

        foreach ($material->subjects as $subject) {
            foreach ($material->gradeLevels as $grade) {
                $mapping = DB::table('curriculum_subjects')
                    ->where('curriculum_id', $material->curriculum_id)
                    ->where('subject_id', $subject->id)
                    ->where('grade_level_id', $grade->id)
                    ->where('status', 'active')
                    ->where(fn ($query) => $query->whereNull('track_id')->orWhere('track_id', $material->track_id))
                    ->where(fn ($query) => $query->whereNull('strand_id')->orWhere('strand_id', $material->strand_id))
                    ->exists();
                if (!$mapping) {
                    return false;
                }
            }
        }

        return true;
    }

    private function assess(Material $material, string $text, array $configuration): array
    {
        $normalizedText = $this->normalize($text);
        $curriculumTerms = $this->terms([
            $material->curriculum?->name,
            $material->curriculum?->code,
        ]);
        $subjectGradeTerms = $this->terms([
            ...$material->subjects->flatMap(fn ($subject) => [$subject->name, $subject->code, $subject->description])->all(),
            ...$material->gradeLevels->flatMap(fn ($grade) => [$grade->name, $grade->code])->all(),
        ]);
        $mappingTerms = DB::table('curriculum_subjects')
            ->where('curriculum_id', $material->curriculum_id)
            ->whereIn('subject_id', $material->subjects->pluck('id'))
            ->whereIn('grade_level_id', $material->gradeLevels->pluck('id'))
            ->where('status', 'active')
            ->pluck('classification')
            ->filter()
            ->all();
        $keywordTerms = $this->terms([
            $material->curriculum?->description,
            ...$material->subjects->flatMap(fn ($subject) => [$subject->name, $subject->description])->all(),
            ...$material->gradeLevels->flatMap(fn ($grade) => [$grade->name, $grade->code])->all(),
            ...$mappingTerms,
            $material->topic,
            $material->keywords,
            ...preg_split('/[\r\n,;]+/', $configuration['keywords'], -1, PREG_SPLIT_NO_EMPTY),
        ]);
        $structureTerms = self::STRUCTURE_TERMS;
        $matched = [];
        $missing = [];

        $criteria = [
            'curriculum_alignment' => $this->coverage($curriculumTerms, $normalizedText, $matched, $missing),
            'subject_grade_alignment' => $this->coverage($subjectGradeTerms, $normalizedText, $matched, $missing),
            'keyword_coverage' => $this->coverage($keywordTerms, $normalizedText, $matched, $missing),
            'instructional_structure' => $this->coverage($structureTerms, $normalizedText, $matched, $missing),
            'metadata_completeness' => $this->metadataScore($material),
            'readable_text' => min(100, (int) floor(mb_strlen(trim($text)) / 2)),
        ];

        $breakdown = [];
        $score = 0.0;
        foreach ($criteria as $key => $criterionScore) {
            $weight = (int) $configuration['weights'][$key];
            $weighted = $criterionScore * $weight / 100;
            $score += $weighted;
            $breakdown[$key] = [
                'label' => self::WEIGHT_LABELS[$key],
                'score' => $criterionScore,
                'weight' => $weight,
                'weighted_score' => round($weighted, 2),
            ];
        }

        return [
            'score' => round($score, 2),
            'matched_keywords' => array_slice(array_values(array_unique($matched)), 0, 100),
            'missing_keywords' => array_slice(array_values(array_unique($missing)), 0, 100),
            'breakdown' => $breakdown,
        ];
    }

    private function coverage(array $terms, string $text, array &$matched, array &$missing): int
    {
        if (!$terms) {
            return 0;
        }
        $hits = 0;
        foreach ($terms as $term) {
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $text) === 1) {
                $matched[] = $term;
                $hits++;
            } else {
                $missing[] = $term;
            }
        }

        return (int) round($hits * 100 / count($terms));
    }

    private function metadataScore(Material $material): int
    {
        $checks = [
            filled($material->title),
            filled($material->description),
            filled($material->topic),
            filled($material->keywords),
            $material->curriculum_id !== null,
            $material->subjects->isNotEmpty(),
            $material->gradeLevels->isNotEmpty(),
        ];

        return (int) round(count(array_filter($checks)) * 100 / count($checks));
    }

    private function terms(array $values): array
    {
        $terms = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $value = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
            $wordCount = preg_match_all('/[\p{L}\p{N}]+/u', $value);
            if (mb_strlen($value) >= 3 && mb_strlen($value) <= 120 && $wordCount <= 5) {
                $terms[] = $value;
            }
            preg_match_all('/[\p{L}\p{N}]{4,}/u', $value, $words);
            foreach ($words[0] as $word) {
                if (!in_array($word, ['curriculum', 'learning', 'education', 'basic', 'grade', 'level', 'and', 'with', 'for', 'the'], true)) {
                    $terms[] = $word;
                }
            }
        }

        return array_slice(array_values(array_unique($terms)), 0, 80);
    }

    private function normalize(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? ''));
    }

    private function decisionReason(string $outcome, float $score, array $assessment, array $configuration): string
    {
        $thresholds = $assessment['thresholds'];
        if ($outcome === 'auto_approved') {
            return sprintf('Automated review scored %.2f%%, meeting the %d%% auto-approval threshold.', $score, $thresholds['approval']);
        }
        if ($outcome === 'manual_queue') {
            $reason = sprintf('Automated review scored %.2f%%. This is below the %d%% approval threshold and remains in the manual administrator review queue.', $score, $thresholds['approval']);
            if ($assessment['extraction_notes']) {
                $reason .= ' Automatic review could not assess the file text: '.implode(' ', $assessment['extraction_notes']);
            }

            return $reason;
        }

        $missing = implode(', ', array_slice($assessment['missing_keywords'], 0, 8));
        $reason = sprintf('Automated review scored %.2f%%, below the %d%% auto-rejection threshold. Revise the material to better match its selected curriculum, subject, grade, and instructional content.', $score, $thresholds['rejection']);
        if ($missing !== '') {
            $reason .= ' Missing text matches include: '.$missing.'.';
        }
        if ($assessment['extraction_notes']) {
            $reason .= ' File text extraction could not fully read: '.implode(' ', $assessment['extraction_notes']);
        }

        return $reason;
    }
}
