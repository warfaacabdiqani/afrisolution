<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $order->order_number }}</title>
    <style>
        body{font:14px/1.6 Arial,sans-serif;color:#14233f;box-sizing:border-box;max-width:900px;margin:32px auto;padding:12mm}
        header{border-bottom:3px solid #005c5d;padding-bottom:20px}
        h1{color:#005c5d;margin:0}
        table{width:100%;border-collapse:collapse;margin:24px 0}
        th,td{text-align:left;vertical-align:top;padding:10px;border-bottom:1px solid #ddd}
        small{display:block;color:#52647d}
        .signature{margin-top:70px;border-top:1px solid #777;width:260px}
        footer{margin-top:40px;color:#666}
        @page{size:A4;margin:8mm}
        @media print{body{max-width:none;margin:0;padding:12mm}tr{break-inside:avoid}button{display:none}}
    </style>
</head>
<body>
    @include('clinic.document-header')
    <h2>Laboratory Request · {{ $order->order_number }} · {{ $order->order_date->format('M j, Y') }}</h2>
    <p>Status: {{ config('laboratory.statuses.'.$order->status) }} · Priority: {{ config('laboratory.priorities.'.$order->priority) }}</p>
    <p><strong>Patient: {{ $order->patient->full_name }}</strong><br>{{ $order->patient->patient_number }} · {{ ucfirst($order->patient->gender) }} · {{ $order->patient->age ?? '—' }} years</p>
    <p><strong>Ordering Doctor: {{ $order->doctor->full_name }}</strong><br>{{ $order->doctor->specialties->pluck('name')->join(', ') }}<br>License: {{ $order->doctor->license_number ?? '—' }}</p>
    @if($order->clinical_indication)<p><strong>Clinical indication:</strong> {{ $order->clinical_indication }}</p>@endif
    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Laboratory Test</th>
                <th>Category</th>
                <th>Specimen</th>
                <th>Instructions</th>
            </tr>
        </thead>
        <tbody>
            @foreach($order->items as $index => $item)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td><strong>{{ $item->test_name }}</strong>@if($item->test_code)<small>Code: {{ $item->test_code }}</small>@endif</td>
                    <td>{{ config('laboratory.categories.'.$item->category, $item->category ?? '—') }}</td>
                    <td>{{ config('laboratory.specimen_types.'.$item->specimen_type, $item->specimen_type ?? '—') }}</td>
                    <td>{{ $item->instructions ?: '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if($order->notes)<p><strong>Notes:</strong> {{ $order->notes }}</p>@endif
    @if($documents['show_signature'])<div class="signature">Doctor signature / stamp</div>@endif
    <footer>{{ $clinic->name }} · {{ $order->branch->name }}</footer>
</body>
</html>
