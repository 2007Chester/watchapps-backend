<?php

namespace App\Mcp;

final class Tools
{
    public const LIMITS = ['apk' => 1, 'icon' => 1, 'animated_icon' => 1, 'screenshot' => 8, 'watch_screenshot' => 8, 'aod_screenshot' => 6, 'push_notification' => 1];

    private static function tool(string $name, string $description, array $properties = [], array $required = [], bool $write = false): array
    {
        $securitySchemes = [['type' => 'oauth2', 'scopes' => $write ? OAuth::SCOPES : [OAuth::SCOPES[0]]]];
        $meta = ['securitySchemes' => $securitySchemes];
        if ($name === 'upload_files') {
            $meta['openai/fileParams'] = ['files'];
        }

        return compact('name', 'description', 'securitySchemes') + [
            'inputSchema' => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => ! $write, 'destructiveHint' => $name === 'edit_draft', 'openWorldHint' => false],
            '_meta' => $meta];
    }

    public static function all(): array
    {
        $str = fn (int $max) => ['type' => 'string', 'minLength' => 1, 'maxLength' => $max];
        $id = ['type' => 'integer', 'minimum' => 1];
        $date = $str(10) + ['description' => 'YYYY-MM-DD, Moscow, inclusive'];
        $text = ['title' => $str(255), 'description' => $str(12000)];
        $request = $str(80) + ['description' => 'Unique request key. Reuse for retries only.'];
        $file = ['type' => 'object', 'properties' => array_fill_keys(['download_url', 'file_id', 'mime_type', 'file_name'], ['type' => 'string']),
            'required' => ['download_url', 'file_id'], 'additionalProperties' => false];

        return [
            self::tool('list_watchfaces', 'Search own watch faces by name or package. Page size 15.', [
                'search' => $str(120), 'status' => ['type' => 'string', 'enum' => ['draft', 'published']], 'before_id' => $id]),
            self::tool('get_watchface', 'Read one card, revision, file counts and WFF status. Text only if requested.',
                ['id' => $id, 'include_text' => ['type' => 'boolean']], ['id']),
            self::tool('statistics', 'Totals and top five by developer revenue for own watch faces. Optional single ID. Up to 366 days.',
                ['from' => $date, 'to' => $date, 'id' => $id], ['from', 'to']),
            self::tool('categories', 'Available watch face category IDs.'),
            self::tool('create_draft', 'Create a Russian draft for the Russia/CIS market only. Confirm market and price first. Zero means free.',
                $text + ['market' => ['type' => 'string', 'enum' => ['CIS']], 'price_rub' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000000],
                    'category_id' => $id, 'request_key' => $request], ['title', 'description', 'market', 'price_rub', 'category_id', 'request_key'], true),
            self::tool('edit_draft', 'Change only requested Russian text on an unpublished draft. Read revision first.',
                ['id' => $id, 'revision' => $str(64)] + $text, ['id', 'revision'], true),
            self::tool('upload_files', 'Queue ChatGPT attachments in order for one empty draft slot. For a signed WFF APK supply expected package_name. Check upload_status.',
                ['id' => $id, 'kind' => ['type' => 'string', 'enum' => array_keys(self::LIMITS)], 'files' => ['type' => 'array', 'items' => $file, 'minItems' => 1, 'maxItems' => 8],
                    'package_name' => $str(200), 'request_key' => $request], ['id', 'kind', 'files', 'request_key'], true),
            self::tool('upload_status', 'Check a background upload. Check get_watchface for final WFF validation.', ['job_id' => $str(64)], ['job_id']),
        ];
    }

    public static function validate(array $schema, mixed $v, string $field = 'arguments'): void
    {
        $valid = match ($schema['type']) {
            'object' => is_array($v) && ! array_diff_key($v, (array) $schema['properties']) && ! array_diff($schema['required'], array_keys($v)),
            'integer' => is_int($v) && $v >= $schema['minimum'] && $v <= ($schema['maximum'] ?? PHP_INT_MAX),
            'boolean' => is_bool($v),
            'array' => is_array($v) && array_is_list($v) && count($v) >= $schema['minItems'] && count($v) <= $schema['maxItems'],
            'string' => is_string($v) && mb_strlen(trim($v)) >= ($schema['minLength'] ?? 0) && mb_strlen($v) <= ($schema['maxLength'] ?? 8192),
        };
        Problem::check($valid && (! isset($schema['enum']) || in_array($v, $schema['enum'], true)), 'Invalid '.$field.' or missing required field.');
        if (is_array($v)) {
            foreach ($v as $k => $value) {
                self::validate($schema['items'] ?? ((array) $schema['properties'])[$k], $value, (string) $k);
            }
        }
    }
}
