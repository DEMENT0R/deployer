<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instances', function (Blueprint $table) {
            // Список ключей, которые админ добавил к штатному env_visible_keys для этого
            // инстанса. Сами значения живут только в .env — здесь лишь имена, иначе
            // пришлось бы держать второй источник правды рядом с файлом.
            $table->json('custom_env_keys')->nullable()->after('test_command');
        });
    }

    public function down(): void
    {
        Schema::table('instances', function (Blueprint $table) {
            $table->dropColumn('custom_env_keys');
        });
    }
};
