<?php

namespace App\Http\Controllers\Api\V1\Logistics;

use App\Http\Requests\Logistics\StoreReportRequest;
use App\Models\Logistics\Report;
use App\Services\Logistics\AuditLogger;
use App\Services\Logistics\JourneyFeedbackService;
use Illuminate\Http\Request;

class ReportController extends ApiController
{
    public function __construct(private AuditLogger $auditLogger)
    {
    }

    /**
     * Portal-created reports (they carry a title) start as drafts and are sent
     * with POST /reports/{id}/submit; other clients' reports are submitted at once.
     */
    public function store(StoreReportRequest $request)
    {
        $data = $request->validated();
        $isPortalDraft = filled($data['payload']['title'] ?? null);

        $status = $data['status'] ?? ($isPortalDraft ? Report::STATUS_DRAFT : Report::STATUS_SUBMITTED);
        $data['status'] = $status;
        $data['submitted_at'] = $status === Report::STATUS_SUBMITTED ? now() : null;
        $data['created_by'] = $request->user()?->id;

        $report = Report::create($data);

        $this->auditLogger->log(
            $status === Report::STATUS_DRAFT ? 'report_created' : 'report_submitted',
            $request->user(),
            'report',
            (string) $report->id,
            $data,
            $request
        );

        return $this->success([
            'report' => $report->load('creator')->toPortalArray(),
        ], 201);
    }

    public function index(Request $request)
    {
        $query = Report::query()->with('creator')->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('type')) {
            $query->where('report_type', $request->type);
        } else {
            // Passenger trip feedback has its own view on the journey.
            $query->where('report_type', '!=', JourneyFeedbackService::REPORT_TYPE);
        }

        if ($request->filled('submittedBy')) {
            $query->where('created_by', $request->submittedBy);
        }

        return $this->success([
            'reports' => $query->paginate(20)->through(fn (Report $report) => $report->toPortalArray()),
        ]);
    }

    public function pending()
    {
        return $this->success([
            'reports' => Report::with('creator')
                ->where('status', Report::STATUS_PENDING)
                ->paginate(20)
                ->through(fn (Report $report) => $report->toPortalArray()),
        ]);
    }

    /**
     * Send a draft report for review.
     */
    public function submit(Request $request, int $id)
    {
        $report = Report::find($id);
        if (! $report) {
            return $this->error('Report not found', 'NOT_FOUND', 404);
        }

        $user = $request->user();
        $isOwner = (int) $report->created_by === (int) $user?->id;
        $isManager = in_array($user?->scmRole(), ['logistics_manager', 'admin'], true);
        if (! $isOwner && ! $isManager) {
            return $this->error('Only the author or a Logistics Manager can submit this report', 'FORBIDDEN', 403);
        }

        if ($report->status !== Report::STATUS_DRAFT) {
            return $this->error('Only draft reports can be submitted', 'INVALID_STATE', 422);
        }

        $report->update([
            'status' => Report::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ]);

        $this->auditLogger->log('report_submitted', $user, 'report', (string) $report->id, ['status' => Report::STATUS_SUBMITTED], $request);

        return $this->success([
            'report' => $report->fresh('creator')->toPortalArray(),
        ]);
    }
}
