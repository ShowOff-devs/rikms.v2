<?php

namespace App\Console\Commands;

use App\Models\Research;
use App\Services\Reports\DocumentTypeResolver;
use Illuminate\Console\Command;

class AuditReportClassification extends Command
{
    protected $signature = 'rikms:report-classification-audit {--json : Emit machine-readable JSON}';

    protected $description = 'Dry-run explicit and legacy research document classification without modifying records';

    public function handle(DocumentTypeResolver $resolver): int
    {
        $summary = [
            'total' => 0,
            'explicit' => 0,
            'legacy' => 0,
            'legacy-default' => 0,
            'ambiguous-legacy' => 0,
            'invalid-explicit' => 0,
            'ambiguous_ids' => [],
        ];

        Research::query()
            ->with(['files' => fn ($query) => $query
                ->where('status', 'active')
                ->whereNull('archived_at')])
            ->orderBy('id')
            ->chunkById(200, function ($records) use ($resolver, &$summary): void {
                foreach ($records as $research) {
                    $inspection = $resolver->inspect($research);
                    $summary['total']++;
                    $summary[$inspection['source']]++;

                    if ($inspection['ambiguous']) {
                        $summary['ambiguous_ids'][] = $research->id;
                    }
                }
            });

        if ($this->option('json')) {
            $this->line((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['Classification', 'Count'], collect($summary)
            ->except('ambiguous_ids')
            ->map(fn (mixed $count, string $key): array => [$key, $count])
            ->values()
            ->all());
        $this->line('Ambiguous record IDs: '.($summary['ambiguous_ids'] === []
            ? 'none'
            : implode(', ', $summary['ambiguous_ids'])));

        return self::SUCCESS;
    }
}
