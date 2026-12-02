<?php

namespace App\Services;

use App\Models\{Branch, Medication, Patient};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PharmacyAccessService
{
    public function context(Request $request, ?string $permission = null, ?string $feature = null): array
    {
        $access = app(ClinicAccessService::class);
        $context = $access->authorize($request, 'pharmacy', $permission);
        if ($feature && empty($context['features'][$feature])) {
            $access->deny('PLAN_FEATURE_UNAVAILABLE', 'Your current plan does not include this feature.');
        }

        return $context;
    }

    public function can(array $context, string $permission): bool
    {
        return app(ClinicAccessService::class)->can($context['permissions'], $permission);
    }

    public function branchId(array $context, ?int $requestedBranchId = null): int
    {
        $branchId = $requestedBranchId ?: (int) $context['branch']->id;
        abort_unless($context['branches']->contains('id', $branchId), 403, 'Select an authorized branch.');

        return $branchId;
    }

    public function settings(array $context): array
    {
        return app(ClinicSettingsService::class)->section((int) $context['clinic']->id, 'pharmacy');
    }

    public function currency(array $context): string
    {
        return (string) app(ClinicSettingsService::class)->get((int) $context['clinic']->id, 'billing.currency', 'USD');
    }

    public function activeMedication(int $medicationId): Medication
    {
        return Medication::where('active', true)->findOrFail($medicationId);
    }

    public function activeBranch(array $context, int $branchId): Branch
    {
        abort_unless($context['branches']->contains('id', $branchId), 403, 'Select an authorized branch.');

        return Branch::where('status', 'active')->findOrFail($branchId);
    }

    public function activePatient(int $patientId): Patient
    {
        $patient = Patient::findOrFail($patientId);
        if ($patient->status !== 'active') {
            throw ValidationException::withMessages(['patient_id' => 'Select an active patient.']);
        }

        return $patient;
    }

    public function audit(array $context, string $action, array $ids): void
    {
        app(PlatformService::class)->audit(request()->user()->id, 'pharmacy.'.$action, 'tenant', $context['clinic']->id, $ids);
    }
}
