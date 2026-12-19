<?php

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use studioespresso\janitor\Services\Scan;

return new class extends Migration
{
    public function up(): void
    {
        // Kept on an upgrade from Janitor 1 (Craft 5): same table, same columns
        if (Schema::hasTable(Scan::TABLE)) {
            return;
        }

        Schema::create(Scan::TABLE, function (Blueprint $table) {
            $table->integer('assetId')->primary();
            $table->integer('volumeId')->index();
            $table->unsignedBigInteger('size')->nullable()->index();
            $table->dateTime('scannedAt');
            $table->foreign('assetId')->references('id')->on(Table::ASSETS)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Scan::TABLE);
    }
};
