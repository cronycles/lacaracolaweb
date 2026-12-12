<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

class AvailabilityLockService
{
    public function synchronize(Closure $operation): mixed
    {
        return DB::transaction(function () use ($operation): mixed {
            $lock = DB::table('property_availability_locks')
                ->where('property_key', 'primary')
                ->lockForUpdate()
                ->first();

            if ($lock === null) {
                throw new LogicException('The primary property availability lock has not been seeded.');
            }

            return $operation();
        });
    }
}
