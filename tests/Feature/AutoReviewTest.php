<?php

namespace Tests\Feature;

use App\Models\Curriculum;
use App\Models\Material;
use App\Models\Subject;
use App\Models\User;
use App\Services\AutoReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AutoReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $contributor;
    private Curriculum $curriculum;
    private Subject $subject;
    private int $gradeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contributor = User::factory()->create(['role' => 'contributor']);
        $this->curriculum = Curriculum::create([
            'name' => 'DepEd High School Science Curriculum',
            'code' => 'DEPED-HS-SCI',
            'status' => 'active',
        ]);
        $this->subject = Subject::create([
            'name' => 'Integrated Science',
            'code' => 'SCI-HS',
            'description' => 'ecosystems, biodiversity, and food chains',
            'status' => 'active',
        ]);
        $this->gradeId = (int) DB::table('grade_levels')->where('code', 'G7')->value('id');
        DB::table('curriculum_subjects')->insert([
            'curriculum_id' => $this->curriculum->id,
            'subject_id' => $this->subject->id,
            'grade_level_id' => $this->gradeId,
            'classification' => 'core',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_eligible_high_school_submission_is_scored_approved_and_logged(): void
    {
        $content = 'DepEd High School Science Curriculum Integrated Science Grade 7 ecosystems biodiversity food chains. '
            .'Learning objectives competencies learning outcomes materials needed procedure learning activities activities '
            .'assessment evaluation reflection references lesson proper module introduction. '.str_repeat('science lesson content ', 20);
        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), $this->payload($content))
            ->assertRedirect(route('contributor.submissions'))
            ->assertSessionHas('status', 'Material automatically approved and published.');

        $material = Material::where('title', 'Science learning module')->firstOrFail();
        $this->assertSame('Approved', $material->status);
        $this->assertSame('auto_approved', $material->auto_review_outcome);
        $this->assertGreaterThanOrEqual(80, $material->auto_review_score);
        $this->assertNotNull($material->published_at);
        $this->assertContains('integrated science', $material->auto_review_matched_keywords);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'material.auto_approved',
            'subject_type' => Material::class,
            'subject_id' => $material->id,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('admin.review', $material))
            ->assertOk()->assertSee('"auto_review_outcome":"auto_approved"', false);
    }

    public function test_low_score_is_auto_rejected_with_revision_feedback_and_log(): void
    {
        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), $this->payload('Unrelated text with enough readable content to evaluate.'))
            ->assertRedirect(route('contributor.submissions'))
            ->assertSessionHas('status', 'Material automatically rejected. Review the feedback and revise it before resubmitting.');

        $material = Material::where('title', 'Science learning module')->firstOrFail();
        $this->assertSame('Rejected', $material->status);
        $this->assertSame('auto_rejected', $material->auto_review_outcome);
        $this->assertLessThan(40, $material->auto_review_score);
        $this->assertDatabaseHas('activity_logs', ['action' => 'material.auto_rejected', 'subject_id' => $material->id]);
        $this->assertDatabaseCount('notifications', 1);
        $this->actingAs($this->contributor)->get(route('contributor.detail', $material))
            ->assertOk()->assertSee('"auto_review_outcome":"auto_rejected"', false)
            ->assertSee('"auto_review_missing_keywords"', false);
    }

    public function test_pdf_without_extractable_text_is_queued_for_manual_review(): void
    {
        $stream = 'BT (short) Tj ET';
        $scannedPdf = UploadedFile::fake()->createWithContent(
            'scanned-lesson.pdf',
            "%PDF-1.4\n1 0 obj\n<< /Length ".strlen($stream)." >>\nstream\n".$stream."\nendstream\nendobj\n%%EOF",
        );

        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), [
            ...$this->payload(''),
            'attachments' => [$scannedPdf],
        ])->assertRedirect(route('contributor.submissions'))
            ->assertSessionHas('status', 'Material submitted for manual administrator review.');

        $material = Material::where('title', 'Science learning module')->firstOrFail();
        $this->assertSame('Pending', $material->status);
        $this->assertSame('manual_queue', $material->auto_review_outcome);
        $log = DB::table('activity_logs')->where('action', 'material.manual_queue')->where('subject_id', $material->id)->first();
        $this->assertStringContainsString('could not assess the file text', json_decode($log->details, true)['reason']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'material.manual_queue', 'subject_id' => $material->id]);
    }

    public function test_contributor_resubmission_is_assessed_again_and_replaces_the_current_decision(): void
    {
        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), $this->payload(str_repeat('unrelated ', 6)))
            ->assertRedirect(route('contributor.submissions'));
        $material = Material::where('title', 'Science learning module')->firstOrFail();
        $this->assertSame('Rejected', $material->status);

        $content = 'DepEd High School Science Curriculum Integrated Science Grade 7 ecosystems biodiversity food chains. '
            .'Learning objectives competencies learning outcomes materials needed procedure learning activities activities '
            .'assessment evaluation reflection references lesson proper module introduction. '.str_repeat('science lesson content ', 20);
        $this->actingAs($this->contributor)->put(route('contributor.update', $material), [
            ...$this->payload($content),
            'intent' => 'submit',
        ])->assertRedirect(route('contributor.submissions'))
            ->assertSessionHas('status', 'Material automatically approved and published.');

        $material->refresh();
        $this->assertSame('Approved', $material->status);
        $this->assertSame('auto_approved', $material->auto_review_outcome);
        $this->assertDatabaseHas('activity_logs', ['action' => 'material.auto_rejected', 'subject_id' => $material->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'material.auto_approved', 'subject_id' => $material->id]);
    }

    public function test_middle_band_is_queued_and_auto_reject_can_be_disabled(): void
    {
        app(AutoReviewService::class)->saveSettings([
            'approval_threshold' => 80,
            'rejection_threshold' => 0,
            'auto_reject_enabled' => true,
            'weights' => AutoReviewService::WEIGHTS,
            'keywords' => '',
        ]);
        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), $this->payload(str_repeat('unrelated ', 6)))
            ->assertRedirect(route('contributor.submissions'));

        $material = Material::where('title', 'Science learning module')->firstOrFail();
        $this->assertSame('Pending', $material->status);
        $this->assertSame('manual_queue', $material->auto_review_outcome);
        $this->assertDatabaseHas('activity_logs', ['action' => 'material.manual_queue', 'subject_id' => $material->id]);

        app(AutoReviewService::class)->saveSettings([
            'approval_threshold' => 80,
            'rejection_threshold' => 40,
            'auto_reject_enabled' => false,
            'weights' => AutoReviewService::WEIGHTS,
            'keywords' => '',
        ]);
        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), [...$this->payload('unrelated'), 'title' => 'Second science resource'])
            ->assertRedirect(route('contributor.submissions'));
        $second = Material::where('title', 'Second science resource')->firstOrFail();
        $this->assertSame('Pending', $second->status);
        $this->assertSame('manual_queue', $second->auto_review_outcome);
    }

    public function test_drafts_and_non_instructional_archives_are_not_scored(): void
    {
        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), [
            ...$this->payload('DepEd High School Science Curriculum Integrated Science Grade 7'),
            'intent' => 'draft',
        ])->assertRedirect(route('contributor.submissions'));
        $draft = Material::where('title', 'Science learning module')->firstOrFail();
        $this->assertSame('Draft', $draft->status);
        $this->assertNull($draft->auto_review_score);

        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), [
            'attachment_type' => Material::TYPE_GENERAL_HISTORICAL_ARCHIVE,
            'title' => 'Historical record',
            'attachments' => [UploadedFile::fake()->createWithContent('archive.txt', 'Historical notes')],
        ])->assertRedirect(route('contributor.submissions'));
        $archive = Material::where('title', 'Historical record')->firstOrFail();
        $this->assertSame('Pending', $archive->status);
        $this->assertNull($archive->auto_review_score);
    }

    public function test_admin_settings_validate_threshold_order_and_weight_total(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.system-settings'))->assertOk()->assertSee('"approval_threshold":80', false);
        $this->actingAs($admin)->from(route('admin.system-settings'))->post(route('admin.system-settings.update'), [
            'approval_threshold' => 40,
            'rejection_threshold' => 40,
            'auto_reject_enabled' => '1',
            'weights' => AutoReviewService::WEIGHTS,
        ])->assertSessionHasErrors('rejection_threshold');
        $this->from(route('admin.system-settings'))->post(route('admin.system-settings.update'), [
            'approval_threshold' => 80,
            'rejection_threshold' => 40,
            'weights' => [...AutoReviewService::WEIGHTS, 'keyword_coverage' => 24],
        ])->assertSessionHasErrors('weights');
    }

    public function test_administrator_can_override_automated_decision_without_erasing_its_log(): void
    {
        $content = 'DepEd High School Science Curriculum Integrated Science Grade 7 ecosystems biodiversity food chains. '
            .'Learning objectives competencies learning outcomes materials needed procedure learning activities activities '
            .'assessment evaluation reflection references lesson proper module introduction. '.str_repeat('science lesson content ', 20);
        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), $this->payload($content))
            ->assertRedirect(route('contributor.submissions'));
        $material = Material::where('title', 'Science learning module')->firstOrFail();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->patch(route('admin.materials.status', $material), [
            'status' => 'Rejected',
            'remarks' => 'Administrator override after inspection.',
        ])->assertRedirect(route('admin.queue'));

        $material->refresh();
        $this->assertSame('Rejected', $material->status);
        $this->assertNull($material->auto_review_outcome);
        $this->assertDatabaseHas('activity_logs', ['action' => 'material.auto_approved', 'subject_id' => $material->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'material.reviewed', 'subject_id' => $material->id]);
    }

    public function test_auto_review_logs_support_admin_outcome_filtering(): void
    {
        $this->actingAs($this->contributor)->post(route('contributor.submissions.store'), $this->payload(str_repeat('unrelated ', 6)))
            ->assertRedirect(route('contributor.submissions'));
        $material = Material::where('title', 'Science learning module')->firstOrFail();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.auto-review.logs', ['outcome' => 'auto_rejected']))
            ->assertOk()->assertSee('"outcome":"auto_rejected"', false)
            ->assertSee($material->title);
    }

    private function payload(string $text): array
    {
        return [
            'attachment_type' => Material::TYPE_INSTRUCTIONAL_MATERIAL,
            'title' => 'Science learning module',
            'description' => 'A DepEd high school learning resource.',
            'curriculum_id' => $this->curriculum->id,
            'subjects' => [$this->subject->id],
            'grade_levels' => [$this->gradeId],
            'topic' => 'ecosystems',
            'keywords' => 'biodiversity, food chains',
            'attachments' => [UploadedFile::fake()->createWithContent('science.txt', $text)],
            'intent' => 'submit',
        ];
    }
}
