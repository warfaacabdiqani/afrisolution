<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class WhatsAppTemplateSchema
{
    public function schema(array $components): ?array
    {
        $schema = [
            'header' => 0,
            'body' => 0,
            'format' => null,
            'header_names' => [],
            'body_names' => [],
        ];

        foreach ($components as $component) {
            $type = strtoupper($component['type'] ?? '');
            if ($type === 'FOOTER') {
                continue;
            }
            if (!in_array($type, ['HEADER', 'BODY'], true)) {
                return null;
            }
            if ($type === 'HEADER' && strtoupper($component['format'] ?? 'TEXT') !== 'TEXT') {
                return null;
            }

            preg_match_all('/\{\{(.*?)\}\}/', $component['text'] ?? '', $matches);
            $positional = [];
            $named = [];

            foreach ($matches[1] as $raw) {
                $token = trim($raw);
                if (preg_match('/^[1-9][0-9]*$/', $token)) {
                    $positional[] = (int) $token;
                } elseif (preg_match('/^(?![0-9]+$)[a-z0-9_]{1,64}$/', $token)) {
                    $named[] = $token;
                } else {
                    return null;
                }
            }

            if ($positional !== [] && $named !== []) {
                return null;
            }

            $key = strtolower($type);
            if ($positional !== []) {
                if ($schema['format'] === 'named') {
                    return null;
                }
                $schema['format'] = 'positional';
                $numbers = array_values(array_unique($positional));
                sort($numbers);
                if ($numbers !== range(1, count($numbers))) {
                    return null;
                }
                $schema[$key] = count($numbers);
            } elseif ($named !== []) {
                if ($schema['format'] === 'positional') {
                    return null;
                }
                $schema['format'] = 'named';
                $uniqueNames = array_values(array_unique($named));
                $schema[$key] = count($uniqueNames);
                $schema[$key.'_names'] = $uniqueNames;
            }
        }

        $schema['format'] ??= 'positional';
        return $schema;
    }

    /**
     * Build Meta creation payload and stored component schema from validated template input.
     */
    public function buildCreatePayload(array $input): array
    {
        $headerText = trim((string) ($input['header_text'] ?? ''));
        $bodyText = trim((string) ($input['body_text'] ?? ''));
        $footerText = trim((string) ($input['footer_text'] ?? ''));

        $storedComponents = [];
        if ($headerText !== '') {
            $storedComponents[] = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $headerText];
        }
        $storedComponents[] = ['type' => 'BODY', 'text' => $bodyText];
        if ($footerText !== '') {
            $storedComponents[] = ['type' => 'FOOTER', 'text' => $footerText];
        }

        $schema = $this->schema($storedComponents);
        if ($schema === null) {
            throw ValidationException::withMessages([
                'body_text' => 'Variables must be either sequential numbers ({{1}}, {{2}}) or lowercase named variables ({{customer_name}}), without mixing formats.',
            ]);
        }

        $examples = $input['examples'] ?? [];
        $metaComponents = $storedComponents;
        foreach ($metaComponents as &$component) {
            $kind = strtolower($component['type']);
            if (!in_array($kind, ['header', 'body'], true)) {
                continue;
            }
            $count = $schema[$kind];
            if ($count === 0) {
                continue;
            }
            $values = $examples[$kind] ?? [];
            if (!is_array($values) || !array_is_list($values) || count($values) !== $count) {
                throw ValidationException::withMessages([
                    'examples.'.$kind => 'Provide a sample value for each '.$kind.' variable.',
                ]);
            }
            $trimmed = [];
            foreach ($values as $value) {
                $text = trim((string) $value);
                if ($text === '') {
                    throw ValidationException::withMessages([
                        'examples.'.$kind => 'Sample values for '.$kind.' variables cannot be empty.',
                    ]);
                }
                $trimmed[] = $text;
            }
            if ($schema['format'] === 'named') {
                $pairs = [];
                foreach ($trimmed as $index => $text) {
                    $pairs[] = ['param_name' => $schema[$kind.'_names'][$index], 'example' => $text];
                }
                $component['example'] = [$kind.'_text_named_params' => $pairs];
            } else {
                $component['example'] = $kind === 'header'
                    ? ['header_text' => $trimmed]
                    : ['body_text' => [$trimmed]];
            }
        }
        unset($component);

        $payload = [
            'name' => $input['name'],
            'language' => $input['language'],
            'category' => $input['category'],
            'components' => $metaComponents,
        ];
        if ($schema['format'] === 'named') {
            $payload['parameter_format'] = 'NAMED';
        }

        return ['payload' => $payload, 'components' => $storedComponents];
    }
}
