<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! filled(config('database.connections.mongodb.dsn'))) {
            return;
        }

        foreach ($this->collections() as $collection) {
            $mongoCollection = DB::connection('mongodb')->getCollection($collection);
            $indexName = $collection.'_idempotency_key_unique';
            $indexExists = collect(iterator_to_array($mongoCollection->listIndexes()))
                ->contains(fn ($index): bool => $index->getName() === $indexName);

            if (! $indexExists) {
                $mongoCollection->createIndex(
                    ['idempotency_key' => 1],
                    ['name' => $indexName, 'unique' => true, 'sparse' => true],
                );
            }
        }
    }

    public function down(): void
    {
        if (! filled(config('database.connections.mongodb.dsn'))) {
            return;
        }

        foreach ($this->collections() as $collection) {
            DB::connection('mongodb')
                ->getCollection($collection)
                ->dropIndex($collection.'_idempotency_key_unique');
        }
    }

    /** @return array<int, string> */
    private function collections(): array
    {
        return ['pdf_parsing_results', 'ai_metadata', 'sdg_classifications'];
    }
};
