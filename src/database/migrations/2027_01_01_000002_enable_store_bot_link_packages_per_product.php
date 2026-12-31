<?php

use App\Services\Telegram\TelegramUiIcons;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ICONS = [
        'menu.link_mobile' => ['Paket Link: HP', '📱'],
        'menu.link_desktop' => ['Paket Link: PC / Laptop', '💻'],
        'menu.link_tv' => ['Paket Link: TV', '📺'],
        'menu.link_details' => ['Paket Link: Detail Pesanan', '🧾'],
        'menu.link_txt' => ['Paket Link: Unduh TXT', '⬇️'],
    ];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('link_package_store_bot_enabled')->default(false);
        });

        foreach (self::ICONS as $key => [$label, $emoji]) {
            DB::table('telegram_ui_icons')->insert([
                'key' => $key,
                'label' => $label,
                'fallback_emoji' => $emoji,
                // These slots are applied by key; they do not replace glyphs in legacy copy.
                'source_emoji' => null,
                'sort_order' => 250,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Cache::forget(TelegramUiIcons::CACHE_KEY);
    }

    public function down(): void
    {
        DB::table('telegram_ui_icons')->whereIn('key', array_keys(self::ICONS))->delete();
        Cache::forget(TelegramUiIcons::CACHE_KEY);

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('link_package_store_bot_enabled');
        });
    }
};
