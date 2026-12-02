<?php

namespace App\Http\Controllers;

use App\Services\{ClinicAccessService, ClinicDocumentService, LabOrderService};
use Illuminate\Http\Request;

class LabOrderPrintController extends Controller
{
    public function __invoke(Request $r, ClinicAccessService $a, LabOrderService $s, int $order)
    {
        $c = $a->authorize($r, 'laboratory', 'laboratory.print');
        $record = $s->find($c, $order);
        $s->audit($record, 'printed');

        return response()->view(
            'laboratory.print',
            [
                'order' => $record,
                'clinic' => $c['clinic'],
                'branchName' => $record->branch->name,
            ] + app(ClinicDocumentService::class)->data($c['clinic']->id, 'prescription')
        )->header('Cache-Control', 'private, no-store');
    }
}
