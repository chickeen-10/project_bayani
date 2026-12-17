<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Material;
use App\Services\AutoReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AutoReviewController extends Controller
{
    public function settings(AutoReviewService $autoReview)
    {
        return view('binaaklatan', [
            'page' => 'system-settings',
            'backend' => ['kind' => 'auto-review-settings', 'settings' => $autoReview->settings()],
        ]);
    }

    public function updateSettings(Request $request, AutoReviewService $autoReview)
    {
        $data = $request->validate([
            'approval_threshold' => ['required', 'integer', 'between:0,100'],
            'rejection_threshold' => ['required', 'integer', 'between:0,100'],
            'weights' => ['required', 'array:curriculum_alignment,subject_grade_alignment,keyword_coverage,instructional_structure,metadata_completeness,readable_text'],
            'weights.curriculum_alignment' => ['required', 'integer', 'between:0,100'],
            'weights.subject_grade_alignment' => ['required', 'integer', 'between:0,100'],
            'weights.keyword_coverage' => ['required', 'integer', 'between:0,100'],
            'weights.instructional_structure' => ['required', 'integer', 'between:0,100'],
            'weights.metadata_completeness' => ['required', 'integer', 'between:0,100'],
            'weights.readable_text' => ['required', 'integer', 'between:0,100'],
            'keywords' => ['nullable', 'string', 'max:20000'],
        ]);
        if ($data['rejection_threshold'] >= $data['approval_threshold']) {
            throw ValidationException::withMessages([
                'rejection_threshold' => 'The auto-rejection threshold must be lower than the auto-approval threshold.',
            ]);
        }
        if (array_sum($data['weights']) !== 100) {
            throw ValidationException::withMessages(['weights' => 'Criteria weights must total exactly 100%.']);
        }

        $values = [
            'approval_threshold' => (int) $data['approval_threshold'],
            'rejection_threshold' => (int) $data['rejection_threshold'],
            'auto_reject_enabled' => $request->boolean('auto_reject_enabled'),
            'weights' => $data['weights'],
            'keywords' => $data['keywords'] ?? '',
        ];
        DB::transaction(function () use ($autoReview, $values, $request): void {
            $autoReview->saveSettings($values);
            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'auto_review.settings_updated',
                'details' => [
                    'approval_threshold' => $values['approval_threshold'],
                    'rejection_threshold' => $values['rejection_threshold'],
                    'auto_reject_enabled' => $values['auto_reject_enabled'],
                    'weights' => $values['weights'],
                ],
            ]);
        });

        return redirect()->route('admin.system-settings')->with('status', 'Automated review settings saved.');
    }

    public function logs(Request $request)
    {
        $outcomes = ['auto_approved', 'manual_queue', 'auto_rejected'];
        $query = ActivityLog::query()
            ->whereIn('action', array_map(fn (string $outcome): string => 'material.'.$outcome, $outcomes))
            ->when($request->query('outcome') && in_array($request->query('outcome'), $outcomes, true), fn ($builder) => $builder->where('action', 'material.'.$request->query('outcome')))
            ->latest('created_at')
            ->latest('id');
        $logs = $query->paginate(15)->withQueryString();
        $materialIds = collect($logs->items())->map(fn (ActivityLog $log): int => (int) ($log->details['material_id'] ?? $log->subject_id))->filter()->unique();
        $materials = $materialIds->isEmpty()
            ? collect()
            : Material::withTrashed()->whereIn('id', $materialIds)->get()->keyBy('id');
        $logs->setCollection($logs->getCollection()->map(function (ActivityLog $log) use ($materials): array {
            $details = $log->details ?? [];
            $material = $materials->get((int) ($details['material_id'] ?? $log->subject_id));
            $resourceUrl = null;
            if ($material) {
                $resourceUrl = $material->trashed()
                    ? route('admin.archived.detail', $material->id)
                    : route('admin.review', $material->id);
            }

            return [
                'id' => $log->id,
                'outcome' => $details['outcome'] ?? str_replace('material.', '', $log->action),
                'title' => $details['material_title'] ?? $material?->title ?? 'Unavailable material',
                'resource_url' => $resourceUrl,
                'score' => $details['score'] ?? null,
                'thresholds' => $details['thresholds'] ?? [],
                'matched_keywords' => $details['matched_keywords'] ?? [],
                'missing_keywords' => $details['missing_keywords'] ?? [],
                'breakdown' => $details['breakdown'] ?? [],
                'extraction_notes' => $details['extraction_notes'] ?? [],
                'reason' => $details['reason'] ?? '',
                'created_at' => $log->created_at,
            ];
        }));

        return view('binaaklatan', [
            'page' => 'auto-approval-logs',
            'backend' => ['kind' => 'auto-review-logs', 'logs' => $logs, 'outcomes' => $outcomes],
        ]);
    }

}
