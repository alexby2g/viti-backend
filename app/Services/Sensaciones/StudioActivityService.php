<?php

namespace App\\Services\\Sensaciones;

use App\\Support\\Audit;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\Schema;
use Throwable;

class StudioActivityService
{
    /**
     * Write to VITI's immutable audit ledger. Audit failures must never roll
     * back an otherwise successful Nexora business operation.
     */
    public function record(Request $request, string $action, string $description, array $details = []): void
    {
        if (!Schema::hasTable('auditoria')) {
            return;
        }

        try {
            Audit::log($request, $action, null, $description, $details);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
