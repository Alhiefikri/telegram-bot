<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Supplier;
use App\Models\SupplierCurrencyRate;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\NonTransactionalDatabaseTestCase as TestCase;

final class MwApiWalletConfigurationTest extends TestCase
{
    private const KEY = 'rsk_e1113dfae691c6fac52e8e637efef9ce';

    private const OTHER_KEY = 'rsk_036a06f0998f0b77b1fe6e7f5c625ac8';

    public function test_inactive_connection_blocks_duplicate_creates_without_exposing_the_key_or_fingerprint(): void
    {
        $this->signInAsOwner();

        DB::enableQueryLog();
        try {
            $this->postJson(route('admin.suppliers.store'), $this->connection(['is_active' => false]))->assertOk();
            $supplier = Supplier::query()->sole();
            $fingerprint = $supplier->mwapi_credential_fingerprint;
            $this->assertNotEmpty($fingerprint);

            foreach ([true, false] as $active) {
                $this->postJson(route('admin.suppliers.store'), $this->connection(['name' => 'Duplicate', 'is_active' => $active]))
                    ->assertUnprocessable()->assertJsonValidationErrors('api_key')->assertDontSee(self::KEY)->assertDontSee($fingerprint);
            }

            $this->assertStringNotContainsString(self::KEY, json_encode(DB::getQueryLog(), JSON_THROW_ON_ERROR));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame($supplier->id, Supplier::query()->sole()->id);
        $this->assertArrayNotHasKey('mwapi_credential_fingerprint', $supplier->toArray());
        $audit = AuditLog::query()->where('action', 'supplier.created')->sole()->toJson();
        $this->assertStringNotContainsString(self::KEY, $audit);
        $this->assertStringNotContainsString($fingerprint, $audit);
    }

    public function test_rotation_reassigns_the_key_and_rejects_a_key_owned_by_another_connection(): void
    {
        $this->signInAsOwner();
        $this->postJson(route('admin.suppliers.store'), $this->connection())->assertOk();
        $supplier = Supplier::query()->sole();
        $route = route('admin.suppliers.update', $supplier);

        $this->patchJson($route, $this->connection(['name' => 'Renamed', 'version' => 1]))->assertOk();
        $this->patchJson($route, $this->connection(['name' => 'Renamed', 'api_key' => self::OTHER_KEY, 'version' => 2]))->assertOk();
        $this->postJson(route('admin.suppliers.store'), $this->connection(['name' => 'Second connection', 'is_active' => false]))->assertOk();

        $this->postJson(route('admin.suppliers.store'), $this->connection(['api_key' => self::OTHER_KEY]))
            ->assertUnprocessable()->assertJsonValidationErrors('api_key');
        $this->patchJson($route, $this->connection(['name' => 'Not saved', 'version' => 3]))
            ->assertUnprocessable()->assertJsonValidationErrors('api_key');

        $supplier->refresh();
        $this->assertSame(self::OTHER_KEY, $supplier->api_key);
        $this->assertSame('Renamed', $supplier->name);
        $this->assertSame(3, $supplier->version);
        $this->assertSame(self::KEY, Supplier::query()->whereKeyNot($supplier->id)->sole()->api_key);
    }

    public function test_rotation_with_an_open_wallet_commitment_leaves_the_existing_key_reserved(): void
    {
        $this->signInAsOwner();
        $this->postJson(route('admin.suppliers.store'), $this->connection())->assertOk();
        $supplier = Supplier::query()->sole();
        $supplier->forceFill(['reserved_balance_micros' => 1])->save();

        $this->patchJson(route('admin.suppliers.update', $supplier), $this->connection(['api_key' => self::OTHER_KEY, 'version' => 1]))
            ->assertConflict()->assertJsonValidationErrors('connection');
        $this->postJson(route('admin.suppliers.store'), $this->connection())
            ->assertUnprocessable()->assertJsonValidationErrors('api_key');

        $this->assertSame(self::KEY, $supplier->refresh()->api_key);
        $this->assertSame(1, $supplier->version);
    }

    public function test_provider_change_releases_mwapi_identity_without_claiming_other_provider_keys(): void
    {
        $this->signInAsOwner();
        $this->postJson(route('admin.suppliers.store'), $this->connection())->assertOk();
        $original = Supplier::query()->sole();
        $this->postJson(route('admin.suppliers.store'), $this->connection(['provider' => 'prodseller']))->assertOk();
        $other = Supplier::query()->whereKeyNot($original->id)->sole();

        $this->patchJson(route('admin.suppliers.update', $other), $this->connection(['api_key' => null, 'version' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('api_key');
        $this->assertSame('prodseller', $other->refresh()->provider);

        $this->patchJson(route('admin.suppliers.update', $original), $this->connection(['provider' => 'prodseller', 'api_key' => null, 'version' => 1]))
            ->assertOk();
        $this->postJson(route('admin.suppliers.store'), $this->connection())->assertOk();
        $this->assertNull($original->refresh()->mwapi_credential_fingerprint);
        $this->assertSame(self::KEY, $original->api_key);
    }

    public function test_migration_backfills_inactive_mwapi_without_rewriting_other_provider_identity_or_keys(): void
    {
        $migration = $this->migration();
        $migration->down();
        $mwapiId = $this->legacyConnection('mwapi');
        $otherId = $this->legacyConnection('prodseller', 'verified-provider-account');
        $rowsBefore = DB::table('suppliers')->orderBy('id')->get()->all();

        $migration->up();

        $this->assertNotEmpty(Supplier::findOrFail($mwapiId)->mwapi_credential_fingerprint);
        $other = Supplier::findOrFail($otherId);
        $this->assertNull($other->mwapi_credential_fingerprint);
        $this->assertSame('verified-provider-account', $other->external_account_id);
        $this->signInAsOwner();
        $this->postJson(route('admin.suppliers.store'), $this->connection())
            ->assertUnprocessable()->assertJsonValidationErrors('api_key');

        $migration->down();

        $this->assertFalse(Schema::hasColumn('suppliers', 'mwapi_credential_fingerprint'));
        $this->assertEquals($rowsBefore, DB::table('suppliers')->orderBy('id')->get()->all());
    }

    public function test_migration_rolls_back_if_existing_connections_share_one_mwapi_credential(): void
    {
        $migration = $this->migration();
        $migration->down();
        $firstId = $this->legacyConnection('mwapi');
        $duplicateId = $this->legacyConnection('mwapi');

        try {
            $migration->up();
            $this->fail('The migration accepted duplicate MWAPI credentials.');
        } catch (RuntimeException $exception) {
            $this->assertSame("MWAPI connection {$duplicateId} uses a duplicate API key. Resolve the duplicate before migrating.", $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('suppliers', 'mwapi_credential_fingerprint'));
        $this->assertSame(self::KEY, Supplier::findOrFail($firstId)->api_key);
        $this->assertSame(self::KEY, Supplier::findOrFail($duplicateId)->api_key);

        DB::table('suppliers')->where('id', $duplicateId)->update(['api_key' => Crypt::encryptString(self::OTHER_KEY)]);
        $migration->up();

        $this->assertNotSame(Supplier::findOrFail($firstId)->mwapi_credential_fingerprint, Supplier::findOrFail($duplicateId)->mwapi_credential_fingerprint);
    }

    private function signInAsOwner(): void
    {
        SupplierCurrencyRate::query()->create(['currency' => 'USD', 'exchange_rate_idr' => '16000.000000', 'version' => 1]);
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]))->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function connection(array $overrides = []): array
    {
        return array_replace([
            'name' => 'MWAPI wallet',
            'provider' => 'mwapi',
            'api_key' => self::KEY,
            'currency' => 'USDT',
            'currency_confirmed' => true,
            'is_active' => true,
            'low_balance_threshold_micros' => 0,
        ], $overrides);
    }

    private function legacyConnection(string $provider, ?string $accountId = null): int
    {
        return DB::table('suppliers')->insertGetId([
            'name' => 'Legacy connection',
            'provider' => $provider,
            'api_key' => Crypt::encryptString(self::KEY),
            'currency' => 'USDT',
            'exchange_rate_idr' => 16000,
            'external_account_id' => $accountId,
        ]);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_20_000001_fence_mwapi_wallet_credentials.php');
    }
}
