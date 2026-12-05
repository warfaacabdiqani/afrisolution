<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $p->prescription_number }}</title>
    <style>
        body { font: 14px/1.6 Arial, sans-serif; color: #14233f; box-sizing: border-box; max-width: 900px; margin: 28px auto; padding: 12mm; }
        header { border-bottom: 3px solid #005c5d; padding-bottom: 18px; }
        h1 { color: #005c5d; margin: 0; }
        .rx-doc-title { display: flex; justify-content: space-between; align-items: baseline; margin: 20px 0 8px; }
        .rx-doc-title h2 { margin: 0; color: #0f172a; }
        .rx-doc-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin: 16px 0 20px; padding: 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; }
        th { background: #f0fdfa; color: #005c5d; font-size: 12.5px; text-transform: uppercase; letter-spacing: .03em; }
        th, td { text-align: left; vertical-align: top; padding: 10px; border-bottom: 1px solid #ddd; }
        small { display: block; color: #52647d; }
        .signature { margin-top: 64px; border-top: 1px solid #777; width: 260px; padding-top: 6px; font-size: 13px; }
        footer { margin-top: 36px; padding-top: 12px; border-top: 1px solid #e2e8f0; color: #666; font-size: 12.5px; }
        @page { size: A4; margin: 8mm; }
        @media print {
            body { max-width: none; margin: 0; padding: 10mm; }
            tr { break-inside: avoid; }
            button { display: none; }
        }
    </style>
</head>
<body>
    @include('clinic.document-header')

    <div class="rx-doc-title">
        <h2>{{ $p->prescription_number }} · {{ $p->prescription_date->format('M j, Y') }}</h2>
        <span>{{ config('prescriptions.statuses.'.$p->status) }}@if($p->expires_on) &middot; Valid until {{ $p->expires_on }}@endif</span>
    </div>

    <div class="rx-doc-grid">
        <div>
            <strong>Patient: {{ $p->patient->full_name }}</strong><br>
            {{ $p->patient->patient_number }} &middot; {{ ucfirst($p->patient->gender) }} &middot; {{ $p->patient->age ?? '—' }} years
        </div>
        <div>
            <strong>Prescriber: {{ $p->doctor->full_name }}</strong><br>
            {{ $p->doctor->specialties->pluck('name')->join(', ') }}<br>
            License: {{ $p->doctor->license_number ?? '—' }}
        </div>
    </div>

    @if($p->diagnosis)
        <p><strong>Clinical indication:</strong> {{ $p->diagnosis }}</p>
    @endif

    <table>
        <thead>
            <tr>
                <th>Medication</th>
                <th>Directions</th>
                <th>Duration</th>
                <th>Quantity</th>
            </tr>
        </thead>
        <tbody>
            @foreach($p->items as $item)
                <tr>
                    <td>
                        <strong>{{ $item->medication_name }}</strong>
                        <small>{{ trim($item->strength . ' ' . $item->dosage_form) }}</small>
                    </td>
                    <td>
                        {{ $item->dose }} &middot; {{ config('prescriptions.routes.'.$item->route) }}<br>
                        {{ $item->frequency === 'custom' ? $item->custom_frequency : config('prescriptions.frequencies.'.$item->frequency) }}
                        @if($item->instructions)
                            <small>{{ $item->instructions }}</small>
                        @endif
                    </td>
                    <td>{{ $item->duration }}</td>
                    <td>{{ $item->quantity !== null ? (fmod((float) $item->quantity, 1.0) == 0.0 ? (int) $item->quantity : $item->quantity) : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if($p->notes)
        <p><strong>Notes:</strong> {{ $p->notes }}</p>
    @endif

    @if($documents['show_signature'])
        <div class="signature">Prescriber signature / stamp</div>
    @endif

    <footer>
        {{ $clinic->name }} &middot; {{ $p->branch->name }}<br>
        {{ $documents['prescription_footer'] }}
    </footer>
</body>
</html>
