<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Persistent atomic sequence counter for stock_documents.document_no (R-02).
 *
 * Replaces per-document full table scans on stock_documents with an atomic
 * per-(tenant_key, prefix, year) row counter, seeded from existing rows so
 * incremental upgrades never collide with historical document numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_document_sequences', function (Blueprint $table) {
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('tenant_key');
            $table->string('prefix', 16);
            $table->unsignedSmallInteger('year');
            $table->unsignedBigInteger('last_seq')->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->primary(['tenant_key', 'prefix', 'year']);
            $table->index(['tenant_id']);
        });

        // Seed existing maximum sequences from stock_documents (including soft-deleted rows)
        // so incremental upgrades continue strictly above all pre-existing numbers.
        $maxByKey = [];
        foreach (DB::table('stock_documents')->select(['tenant_id', 'document_no'])->cursor() as $row) {
            if (! is_string($row->document_no) || ! preg_match('/^([A-Z0-9]{2,16})\/(\d{4})\/(\d+)$/', $row->document_no, $matches)) {
                continue;
            }
            $tenantId = $row->tenant_id !== null ? (int) $row->tenant_id : null;
            $tenantKey = $tenantId ?? 0;
            $prefix = $matches[1];
            $year = (int) $matches[2];
            $seq = (int) $matches[3];
            $bucket = "{$tenantKey}|{$prefix}|{$year}";
            if (! isset($maxByKey[$bucket]) || $seq > $maxByKey[$bucket]['last_seq']) {
                $maxByKey[$bucket] = [
                    'tenant_id' => $tenantId,
                    'tenant_key' => $tenantKey,
                    'prefix' => $prefix,
                    'year' => $year,
                    'last_seq' => $seq,
                    'updated_at' => now(),
                ];
            }
        }

        if ($maxByKey !== []) {
            foreach (array_chunk(array_values($maxByKey), 200) as $chunk) {
                DB::table('stock_document_sequences')->insert($chunk);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_document_sequences');
    }
};
