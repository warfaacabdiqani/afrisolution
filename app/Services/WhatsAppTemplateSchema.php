<?php

namespace App\Services;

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
}
