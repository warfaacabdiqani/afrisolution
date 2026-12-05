<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

class ClinicDocumentService
{
    private function encodeAsset(int $tenant, ?array $asset): ?string
    {
        if (! $asset || empty($asset['path']) || empty($asset['mime'])) {
            return null;
        }
        if (! str_starts_with($asset['path'], "clinic-branding/$tenant/") || ! Storage::disk('patient_private')->exists($asset['path'])) {
            return null;
        }

        return 'data:'.$asset['mime'].';base64,'.base64_encode(Storage::disk('patient_private')->get($asset['path']));
    }

    public function data(int $tenant, string $kind): array
    {
        $settings = app(ClinicSettingsService::class);
        $profile = $settings->section($tenant, 'general');
        $documents = $settings->section($tenant, 'documents');
        $branding = $settings->section($tenant, 'branding');
        $logo = ! empty($documents['show_logo'])
            ? $this->encodeAsset($tenant, $branding[$kind.'_logo'] ?? $branding['logo'] ?? null)
            : null;
        $stamp = $this->encodeAsset($tenant, $branding['stamp'] ?? null);

        return compact('profile', 'documents', 'logo', 'stamp', 'kind');
    }
}
