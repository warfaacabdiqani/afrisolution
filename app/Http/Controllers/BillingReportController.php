<?php

namespace App\Http\Controllers;

use App\Services\Billing\BillingMoney;
use App\Services\Billing\BillingReportService;
use App\Services\ClinicAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BillingReportController extends Controller
{
    private function validateFilters(Request $request, array $context): array
    {
        $filters = $request->validate([
            'from' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'branch_id' => ['sometimes', 'required', Rule::in(['all', ...$context['branches']->pluck('id')->map(fn ($id) => (string) $id)->all()])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'tenant_id' => ['prohibited'],
        ]);
        if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
        }

        return $filters;
    }

    public function summary(Request $request, ClinicAccessService $access, BillingReportService $report)
    {
        $context = $access->authorize($request, 'billing');
        $filters = $this->validateFilters($request, $context);

        return response()->json(['data' => $report->summary($context, $filters)]);
    }

    public function export(Request $request, ClinicAccessService $access)
    {
        $context = $access->authorize($request, 'billing');
        $filters = $this->validateFilters($request, $context);

        $timezone = $context['clinic']->timezone;
        $today = now($timezone)->toDateString();
        $from = $filters['from'] ?? Carbon::parse($today, $timezone)->startOfMonth()->toDateString();
        $to = $filters['to'] ?? $today;
        $start = Carbon::createFromFormat('!Y-m-d', $from, $timezone)->utc()->format('Y-m-d H:i:s');
        $end = Carbon::createFromFormat('!Y-m-d', $to, $timezone)->addDay()->utc()->format('Y-m-d H:i:s');
        $branches = $filters['branch_id'] ?? null;
        $branchIds = $branches === null || $branches === 'all'
            ? $context['branches']->pluck('id')->all()
            : [(int) $branches];

        $rows = DB::table('billing_invoices')
            ->leftJoin('branches', function ($join) {
                $join->on('branches.id', '=', 'billing_invoices.branch_id')
                    ->on('branches.tenant_id', '=', 'billing_invoices.tenant_id');
            })
            ->where('billing_invoices.tenant_id', $context['clinic']->id)
            ->whereIn('billing_invoices.branch_id', $branchIds)
            ->whereNull('billing_invoices.voided_at')
            ->whereRaw('COALESCE(billing_invoices.issued_at, billing_invoices.created_at) >= ?', [$start])
            ->whereRaw('COALESCE(billing_invoices.issued_at, billing_invoices.created_at) < ?', [$end])
            ->select(
                'billing_invoices.number',
                'billing_invoices.source_type',
                'billing_invoices.customer_name',
                'billing_invoices.patient_id',
                'billing_invoices.salon_client_id',
                'billing_invoices.currency',
                'billing_invoices.subtotal',
                'billing_invoices.discount',
                'billing_invoices.tax',
                'billing_invoices.total',
                'billing_invoices.paid',
                'billing_invoices.status',
                'billing_invoices.issued_at',
                'billing_invoices.created_at',
                'branches.name as branch_name'
            )
            ->orderByDesc('billing_invoices.id')
            ->limit(5000)
            ->get();

        $filename = "billing-report-{$from}-to-{$to}.csv";

        return response()->streamDownload(function () use ($rows, $timezone) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Invoice #', 'Issued Date', 'Source', 'Customer', 'Branch', 'Currency', 'Subtotal', 'Discount', 'Tax', 'Total', 'Paid', 'Balance', 'Status']);
            foreach ($rows as $row) {
                $totalCents = BillingMoney::cents($row->total);
                $paidCents = BillingMoney::cents($row->paid);
                fputcsv($out, [
                    $row->number,
                    Carbon::parse($row->issued_at ?? $row->created_at, 'UTC')->setTimezone($timezone)->toDateString(),
                    $row->source_type,
                    $row->customer_name,
                    $row->branch_name ?? '',
                    $row->currency,
                    BillingMoney::decimal(BillingMoney::cents($row->subtotal)),
                    BillingMoney::decimal(BillingMoney::cents($row->discount)),
                    BillingMoney::decimal(BillingMoney::cents($row->tax)),
                    BillingMoney::decimal($totalCents),
                    BillingMoney::decimal($paidCents),
                    BillingMoney::decimal($totalCents - $paidCents),
                    $row->status,
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
