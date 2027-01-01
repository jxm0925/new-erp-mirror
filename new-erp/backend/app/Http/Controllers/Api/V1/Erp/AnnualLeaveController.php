<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\Attendance\{
    AnnualLeavePlanService, AnnualLeaveRuleService, AnnualLeaveService, EmployeeHrProfileService
};
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AnnualLeaveController extends Controller
{
    private const YEAR = 'required|integer|between:1900,9998';

    public function __construct(
        private readonly AnnualLeaveRuleService $rules,
        private readonly AnnualLeaveService $leave,
        private readonly EmployeeHrProfileService $profiles,
        private readonly AnnualLeavePlanService $plans,
    ) {}

    public function rules(Request $request): array
    {
        return ['data' => $this->rules->show($request->user())];
    }

    public function saveRules(Request $request): array
    {
        return ['data' => $this->rules->save($request->all(), $request->user())];
    }

    public function ledger(Request $request): array
    {
        return ['data' => $this->leave->listLedger($request->all(), $request->user())];
    }

    public function logs(Request $request): array
    {
        return ['data' => $this->leave->listLogs($request->all(), $request->user())];
    }

    public function adjust(Request $request): array
    {
        return ['data' => $this->leave->manualAdjust($request->all(), $request->user())];
    }

    public function profile(Request $request, int $userLegacyId): array
    {
        return ['data' => $this->profiles->show($userLegacyId, $request->user())];
    }

    public function saveProfile(Request $request, int $userLegacyId): array
    {
        return ['data' => $this->profiles->save($userLegacyId, $request->all(), $request->user())];
    }

    public function uploadProof(Request $request, int $userLegacyId): array
    {
        $data = $request->validate(['file' => 'required|file']);

        return ['data' => $this->profiles->uploadProof($userLegacyId, $data['file'], $request->user())];
    }

    public function previewProof(Request $request, int $userLegacyId): StreamedResponse
    {
        return $this->profiles->previewProof($userLegacyId, $request->user(), $request->boolean('download'));
    }

    public function resignPreview(Request $request, int $userLegacyId): array
    {
        $data = $request->validate(['resign_date' => 'required|date_format:Y-m-d', 'year' => self::YEAR]);

        return ['data' => $this->leave->previewResignSettlement(
            $userLegacyId, $data['resign_date'], (int) $data['year'], $request->user()
        )];
    }

    public function resignSettle(Request $request, int $userLegacyId): array
    {
        return ['data' => $this->leave->commitResignSettlement($userLegacyId, $request->all(), $request->user())];
    }

    public function yearEndPreview(Request $request): array
    {
        $data = $request->validate(['year' => self::YEAR]);

        return ['data' => $this->leave->previewYearEndClose((int) $data['year'], $request->user())];
    }

    public function yearEndClose(Request $request): array
    {
        $data = $request->validate(['year' => self::YEAR]);

        return ['data' => $this->leave->executeYearEndClose((int) $data['year'], $request->all(), $request->user())];
    }

    public function plans(Request $request): array
    {
        return ['data' => $this->plans->listPlans($request->all(), $request->user())];
    }

    public function createPlan(Request $request): array
    {
        return ['data' => $this->plans->createPlan($request->all(), $request->user())];
    }

    public function showPlan(Request $request, int $planId): array
    {
        $data = $request->validate(['department_legacy_id' => 'nullable|integer|min:1']);
        $department = isset($data['department_legacy_id']) ? (int) $data['department_legacy_id'] : null;

        return ['data' => $this->plans->showPlan($planId, $department, $request->user())];
    }

    public function updatePlan(Request $request, int $planId): array
    {
        return ['data' => $this->plans->updatePlan($planId, $request->all(), $request->user())];
    }

    public function deletePlan(Request $request, int $planId): array
    {
        return ['data' => $this->plans->deleteDraftPlan($planId, $request->user())];
    }

    public function saveItemOverride(Request $request, int $planId, int $userLegacyId): array
    {
        return ['data' => $this->plans->saveItemOverride($planId, $userLegacyId, $request->all(), $request->user())];
    }

    public function commitPlan(Request $request, int $planId): array
    {
        return ['data' => $this->plans->commitPlan($planId, $request->all(), $request->user())];
    }

    public function revertPlan(Request $request, int $planId): array
    {
        return ['data' => $this->plans->revertPlan($planId, $request->all(), $request->user())];
    }
}
