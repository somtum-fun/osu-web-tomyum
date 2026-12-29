<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tomyum_converted_stars', function (Blueprint $table) {
            $table->unsignedSmallInteger('ruleset_id');
            $table->unsignedInteger('beatmap_id');
            $table->char('checksum', 32);
            $table->char('pin', 64);
            $table->unsignedInteger('version');
            $table->double('stars')->nullable();
            $table->timestamp('updated_at');
            $table->primary(['ruleset_id', 'beatmap_id']);
            $table->index(['ruleset_id', 'pin', 'version', 'stars'], 'converted_by_rating');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_converted_stars');
    }
};
