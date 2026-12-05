<?php

namespace App\Http\Controllers;

use App\Http\Requests\LabOrderRequest;
use App\Http\Resources\LabOrderResource;
use App\Models\{Appointment, Doctor, LabTest, Patient};
use App\Services\{ClinicAccessService, LabOrderService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LabOrderController extends Controller
{
    private function filtered(Request $r, array $c, LabOrderService $s)
    {
        $d = $r->validate([
            'search' => 'nullable|string|max:200',
            'status' => ['nullable', Rule::in(array_keys(config('laboratory.statuses')))],
            'priority' => ['nullable', Rule::in(array_keys(config('laboratory.priorities')))],
            'doctor_id' => 'nullable|integer',
            'branch_id' => 'nullable|integer',
            'patient_id' => 'nullable|integer',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => array_filter(['nullable', 'date_format:Y-m-d', $r->filled('from') ? 'after_or_equal:from' : null]),
            'test' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $q = $s->visible($c);
        foreach (['status', 'priority', 'doctor_id', 'branch_id', 'patient_id'] as $f) {
            if (! empty($d[$f])) {
                $q->where($f, $d[$f]);
            }
        }
        if (! empty($d['from'])) {
            $q->whereDate('order_date', '>=', $d['from']);
        }
        if (! empty($d['to'])) {
            $q->whereDate('order_date', '<=', $d['to']);
        }
        if (! empty($d['test'])) {
            $q->whereHas('items', fn ($i) => $i->where('test_name', 'like', '%'.$d['test'].'%'));
        }
        foreach (preg_split('/\s+/', trim($d['search'] ?? '')) as $word) {
            if ($word !== '') {
                $q->where(function ($q) use ($word) {
                    $like = '%'.$word.'%';
                    $q->where('order_number', 'like', $like)
                        ->orWhereHas('patient', fn ($p) => $p->where(function ($p) use ($like) {
                            foreach (['first_name', 'middle_name', 'last_name', 'patient_number', 'phone'] as $f) {
                                $p->orWhere($f, 'like', $like);
                            }
                        }))
                        ->orWhereHas('doctor', fn ($p) => $p->where(function ($p) use ($like) {
                            foreach (['first_name', 'middle_name', 'last_name'] as $f) {
                                $p->orWhere($f, 'like', $like);
                            }
                        }))
                        ->orWhereHas('items', fn ($i) => $i->where('test_name', 'like', $like)->orWhere('test_code', 'like', $like));
                });
            }
        }

        return $q;
    }

    public function index(Request $r, ClinicAccessService $a, LabOrderService $s)
    {
        $c = $a->authorize($r, 'laboratory');

        return LabOrderResource::collection(
            $this->filtered($r, $c, $s)
                ->with(['items', 'patient', 'doctor.specialties', 'branch', 'appointment', 'invoice'])
                ->orderByDesc('order_date')
                ->orderByDesc('id')
                ->paginate($r->integer('per_page', 20))
        );
    }

    public function stats(Request $r, ClinicAccessService $a, LabOrderService $s)
    {
        $c = $a->authorize($r, 'laboratory');
        $q = $s->visible($c);
        if ($r->filled('branch_id')) {
            $q->where('branch_id', $r->integer('branch_id'));
        }

        return response()->json([
            'data' => [
                'total' => (clone $q)->count(),
                'today' => (clone $q)->whereDate('order_date', $c['today'])->count(),
                'ordered' => (clone $q)->where('status', 'ordered')->count(),
                'cancelled' => (clone $q)->where('status', 'cancelled')->count(),
            ],
        ]);
    }

    public function options(Request $r, ClinicAccessService $a)
    {
        $c = $a->authorize($r, 'laboratory');
        $branch = $r->integer('branch_id', $c['branch']->id);
        abort_unless($c['branches']->contains('id', $branch), 403);

        $doctors = Doctor::where('status', 'active')
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $branch));
        if (! $a->can($c['permissions'], 'laboratory.view_all_doctors')) {
            $doctors->where('user_id', $r->user()->id);
        }

        return response()->json([
            'data' => [
                'statuses' => config('laboratory.statuses'),
                'priorities' => config('laboratory.priorities'),
                'categories' => config('laboratory.categories'),
                'specimen_types' => config('laboratory.specimen_types'),
                'common_tests' => config('laboratory.common_tests'),
                'today' => $c['today'],
                'doctors' => $doctors->with('specialties')->orderBy('first_name')->get()->map(fn ($d) => [
                    'id' => $d->id,
                    'full_name' => $d->full_name,
                    'is_self' => $d->user_id === $r->user()->id,
                    'specialty' => $d->specialties->pluck('name')->join(', '),
                ]),
            ],
        ]);
    }

    public function patients(Request $r, ClinicAccessService $a)
    {
        $c = $a->authorize($r, 'laboratory');
        $r->validate(['search' => 'nullable|string|max:100', 'id' => 'nullable|integer']);
        $q = Patient::whereIn('registration_branch_id', $c['branches']->pluck('id'))->where('status', 'active');
        if ($r->filled('id')) {
            $q->whereKey($r->integer('id'));
        }
        foreach (preg_split('/\s+/', trim($r->input('search', ''))) as $word) {
            if ($word !== '') {
                $q->where(function ($q) use ($word) {
                    foreach (['first_name', 'middle_name', 'last_name', 'patient_number', 'phone'] as $f) {
                        $q->orWhere($f, 'like', '%'.$word.'%');
                    }
                });
            }
        }

        return response()->json([
            'data' => $q->orderBy('first_name')->limit(20)->get()->map(fn ($p) => [
                'id' => $p->id,
                'full_name' => $p->full_name,
                'patient_number' => $p->patient_number,
                'age' => $p->age,
                'gender' => $p->gender,
                'phone' => $p->phone,
            ]),
        ]);
    }

    public function appointments(Request $r, ClinicAccessService $a)
    {
        $c = $a->authorize($r, 'laboratory');
        $r->validate(['patient_id' => 'required|integer', 'doctor_id' => 'required|integer', 'branch_id' => 'required|integer']);
        $q = Appointment::whereIn('branch_id', $c['branches']->pluck('id'))
            ->where('branch_id', $r->integer('branch_id'))
            ->where('patient_id', $r->integer('patient_id'))
            ->where('doctor_id', $r->integer('doctor_id'));
        if (! $a->can($c['permissions'], 'laboratory.view_all_doctors')) {
            $q->whereHas('doctor', fn ($d) => $d->where('user_id', $r->user()->id));
        }

        return response()->json([
            'data' => $q->orderByDesc('starts_at')->limit(30)->get(['id', 'appointment_number', 'starts_at']),
        ]);
    }

    public function tests(Request $r, ClinicAccessService $a)
    {
        $a->authorize($r, 'laboratory');
        $r->validate(['search' => 'nullable|string|max:100']);
        $search = $r->input('search', '');

        return response()->json([
            'data' => LabTest::where('active', true)
                ->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('code', 'like', '%'.$search.'%'))
                ->orderBy('name')
                ->limit(30)
                ->get(['id', 'name', 'code', 'category', 'specimen_type', 'price']),
        ]);
    }

    public function storeTest(Request $r, ClinicAccessService $a)
    {
        $a->authorize($r, 'laboratory', 'laboratory.tests.manage');
        $d = $r->validate([
            'tenant_id' => 'prohibited',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:100',
            'specimen_type' => 'nullable|string|max:100',
            'price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
        ]);
        $d['price'] = $d['price'] ?? 0;

        return response()->json(['data' => LabTest::create($d)], 201);
    }

    public function store(LabOrderRequest $r, ClinicAccessService $a, LabOrderService $s)
    {
        return (new LabOrderResource($s->save($a->authorize($r, 'laboratory', 'laboratory.create'), $r->validated())))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $r, ClinicAccessService $a, LabOrderService $s, int $order)
    {
        return new LabOrderResource($s->find($a->authorize($r, 'laboratory'), $order));
    }

    public function update(LabOrderRequest $r, ClinicAccessService $a, LabOrderService $s, int $order)
    {
        return new LabOrderResource($s->save($a->authorize($r, 'laboratory', 'laboratory.update'), $r->validated(), $order));
    }

    public function cancel(Request $r, ClinicAccessService $a, LabOrderService $s, int $order)
    {
        $c = $a->authorize($r, 'laboratory', 'laboratory.cancel');
        $data = $r->validate(['reason' => 'required|string|max:2000']);

        return new LabOrderResource($s->cancel($c, $order, $data['reason']));
    }

    public function activity(Request $r, ClinicAccessService $a, LabOrderService $s, int $order)
    {
        $record = $s->find($a->authorize($r, 'laboratory'), $order);

        return response()->json([
            'data' => DB::table('platform_audit_logs')
                ->where('tenant_id', $record->tenant_id)
                ->where('metadata->lab_order_id', $record->id)
                ->latest('id')
                ->paginate(20, ['id', 'action', 'actor_name', 'created_at']),
        ]);
    }
}
