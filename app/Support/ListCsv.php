<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

final class ListCsv
{
    public static function download(string $table, array $fields, array $rows, mixed $domain): StreamedResponse
    {
        return response()->streamDownload(static function () use ($fields, $rows, $domain): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF\n");
            fputcsv($out, array_map(static fn (array $field): string => html_entity_decode($field['label']), $fields), ',', '"', '');
            foreach ($rows as $row) {
                if (is_string($domain) && $domain !== '' && $domain !== '*' && ($row['domain'] ?? null) !== $domain) {
                    continue;
                }
                $values = [];
                foreach (array_keys($fields) as $key) {
                    $value = $row[$key] ?? '';
                    $value = is_array($value) ? implode(',', $value) : (string) $value;
                    $values[] = preg_match('/\A[\s\x00-\x1f]*[=+@-]/', $value) ? "'".$value : $value;
                }
                fputcsv($out, $values, ',', '"', '');
            }
            fclose($out);
        }, $table.'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }
}
