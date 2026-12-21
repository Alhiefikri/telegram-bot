<?php

use App\Models\Supplier;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            Schema::table('suppliers', function (Blueprint $table): void {
                $table->string('mwapi_credential_fingerprint', 64)->nullable();
                $table->unique('mwapi_credential_fingerprint', 'supplier_mwapi_credential_unique');
            });

            DB::table('suppliers')->where('provider', 'mwapi')->select('id', 'api_key')->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    try {
                        $fingerprint = Supplier::mwApiCredentialFingerprint(Crypt::decryptString($row->api_key));
                    } catch (DecryptException) {
                        throw new RuntimeException("Cannot decrypt the API key for MWAPI connection {$row->id}.");
                    }

                    try {
                        DB::table('suppliers')->where('id', $row->id)->update(['mwapi_credential_fingerprint' => $fingerprint]);
                    } catch (UniqueConstraintViolationException) {
                        throw new RuntimeException("MWAPI connection {$row->id} uses a duplicate API key. Resolve the duplicate before migrating.");
                    }
                }
            });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE suppliers ADD CONSTRAINT supplier_mwapi_credential_scope CHECK ((provider = 'mwapi') = (mwapi_credential_fingerprint IS NOT NULL))");
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE suppliers DROP CONSTRAINT supplier_mwapi_credential_scope');
            }

            Schema::table('suppliers', function (Blueprint $table): void {
                $table->dropUnique('supplier_mwapi_credential_unique');
                $table->dropColumn('mwapi_credential_fingerprint');
            });
        });
    }
};
