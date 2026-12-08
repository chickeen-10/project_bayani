# Material submission and review workflow

Project BAYANI stores contributor material records, review decisions, and notification records in MariaDB. Automated assessment results are stored on `materials`; append-only outcomes are recorded in `activity_logs`.

## Statuses and transitions

| Current state | Allowed next state | Who can cause it |
| --- | --- | --- |
| Draft | Pending | Owner submits it |
| Pending | Approved, Revision Requested, Rejected | Administrator review |
| Revision Requested | Pending | Owner corrects and resubmits |
| Rejected | Pending | Owner corrects and resubmits |
| Approved | Pending | Administrator changes approved material metadata/file; it must be reviewed again |
| Approved | Rejected | Administrator overrides an approval |
| Rejected | Approved | Administrator overrides a rejection |
| Draft, Pending, Revision Requested, Rejected, Approved | Archived | Owner or administrator archives; record is soft-deleted |
| Archived | None | Archived records are retained and excluded from normal pages |

Contributors cannot edit or replace files while a submission is Pending or Approved. They can edit Draft, Revision Requested, and Rejected materials. Draft intent is accepted only while the material is a Draft; other editable states must be resubmitted into Pending. Rejection and revision requests require administrator remarks. Approval remarks are optional.

## Review and publication

- The administrator queue is backed by `materials` and defaults to Pending. Search covers title/description and contributor name; filters include subject, grade, curriculum, contributor, and status.
- An administrator review detail shows material metadata, a securely served attachment, available decisions, and the full append-only review history.
- On contributor submission (not draft save), eligible Instructional / Curricular Materials with active DepEd curriculum mappings, Junior/Senior High grade selections, and attachments are scored from extracted file text and metadata. General Historical Archives and Confidential Records always retain their existing non-automated workflow.
- The default criteria weights are curriculum alignment 15%, subject/grade alignment 25%, keyword/topic coverage 25%, instructional structure 15%, metadata completeness 15%, and readable text 5%. Defaults are 80% for auto-approval and 40% for auto-rejection. Scores between thresholds remain Pending for administrators; auto-rejection can be disabled.
- Text extraction supports bounded TXT, DOCX, XLSX, PPTX, and best-effort PDF text extraction. Scanned, unreadable, unsupported, or unavailable content is noted in the assessment and does not prevent manual review. Text is not retained after scoring.
- Administrators configure thresholds, criteria weights, auto-rejection, and additional curriculum/competency keywords at `/admin/system-settings`. Curriculum, subject, grade, and mapping values are also checked from the existing education catalog. The append-only `/admin/auto-approval-logs` page filters auto-approved, manual-queue, and auto-rejected outcomes and displays score evidence.
- Contributors see score findings and rejection feedback in submission details. Only currently auto-approved resources display the percentage badge; an administrator decision removes that current auto-approved badge while retaining the historical log.
- Only Approved, non-archived records are queryable from public repository, home, and public detail routes. File preview/download routes independently check Approved status, or require the owner contributor/administrator for private states.
- An administrator editing an Approved title, description, taxonomy, curriculum, subject/grade selections, or file moves the resource to Pending and clears `published_at`. Changing an Approved file from contributor controls is forbidden.
- Archiving sets `status=Archived`, clears publication time, and soft-deletes the record in one transaction. It is retained in the database and can be recovered by an authorized database operator; normal route model binding and public queries exclude it.

## Audit and notifications

Each administrator decision appends a `material_reviews` record with material, reviewer, decision, remarks, and timestamp. An `activity_logs` row records actor, previous/new status, review action, remarks, and timestamp. Automated decisions append `material.auto_approved`, `material.manual_queue`, or `material.auto_rejected` entries containing score, threshold snapshot, keyword findings, criteria breakdown, and reason. Archive and metadata re-review actions are also logged. History entries are not overwritten when a material is resubmitted.

Laravel database notifications are sent to active administrators when a contributor submits or resubmits, and to the contributor when the material is approved, revision is requested, or rejected. Notifications appear on the authenticated `/notifications` page. No email or SMS channel is configured or used.

## Authorization

- Guests can see only published materials and attachments.
- Contributors see and manage only their own submissions, and cannot make administrator decisions.
- Administrators can access the queue, review history, secure private previews, and repository management routes.
- Database feature tests use isolated SQLite and fake upload storage. They do not create example submissions in live MariaDB.

## Remaining work

Email/SMS, notification read-state actions, configurable review SLAs, multi-step moderation, and bulk review are outside this phase and remain for Phase 9 or later. Browser-visible verification remains outstanding for this run because Computer Use was stopped by the physical Escape key.
