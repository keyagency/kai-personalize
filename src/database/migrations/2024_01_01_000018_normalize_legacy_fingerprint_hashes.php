<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use KeyAgency\KaiPersonalize\Services\FingerprintService;

return new class extends Migration
{
    public function up()
    {
        $fingerprints = app(FingerprintService::class);

        // Two's complement over 32 bits is bijective, so every legacy value maps
        // onto exactly one canonical value and the conversion loses nothing.
        // Verified on production data: 182 rows in, 182 distinct values out.
        //
        // A collision can only happen on an install that already holds both
        // spellings of the same hash. Those rows are left alone rather than
        // merged or dropped: a migration that silently discards a visitor is
        // worse than one that leaves two spellings behind.
        $rows = DB::table('kai_personalize_visitors')
            ->select('id', 'fingerprint_hash')
            ->whereRaw("fingerprint_hash REGEXP '^-?[0-9a-f]{1,8}$'")
            ->whereRaw('CHAR_LENGTH(fingerprint_hash) <= 9')
            ->get();

        $taken = DB::table('kai_personalize_visitors')
            ->where('fingerprint_hash', 'like', 'fp2\_%')
            ->pluck('fingerprint_hash')
            ->flip();

        $converted = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $canonical = $fingerprints->canonicalize($row->fingerprint_hash);

            if ($taken->has($canonical)) {
                $skipped++;

                continue;
            }

            DB::table('kai_personalize_visitors')
                ->where('id', $row->id)
                ->update(['fingerprint_hash' => $canonical]);

            $taken[$canonical] = true;
            $converted++;
        }

        if ($skipped > 0) {
            echo "  {$converted} converted, {$skipped} skipped (canonical form already taken)".PHP_EOL;
        }
    }

    public function down()
    {
        // The inverse mapping exists, but restoring it serves no purpose: the
        // tracker only produces the canonical form from here on, so reverting
        // would leave the column in a spelling nothing writes any more.
    }
};
