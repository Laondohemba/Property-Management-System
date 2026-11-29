<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates daily rate overrides (RTE-02) and restrictions (RTE-03) per rate plan, room type and
 * date (spec §7.2). A night without a rate_prices row sells at the plan's base price; a night
 * without a rate_restrictions row is open with no stay limits.
 *
 * @migration expand
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rate_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('property_id')->constrained()->restrictOnDelete();
            $table->foreignId('rate_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('room_type_id')->constrained()->restrictOnDelete();
            $table->date('date');
            // Replaces the plan's base price for that night; supplements still apply on top.
            $table->bigInteger('price_minor');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['rate_plan_id', 'room_type_id', 'date'], 'uq_rate_prices');
            $table->index(['property_id', 'date'], 'ix_rate_prices_prop_date');
        });

        Schema::create('rate_restrictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('property_id')->constrained()->restrictOnDelete();
            $table->foreignId('rate_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('room_type_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->boolean('closed')->default(false);
            $table->boolean('closed_to_arrival')->default(false);
            $table->boolean('closed_to_departure')->default(false);
            // Length of stay, checked on the arrival date (spec §6.3).
            $table->unsignedSmallInteger('min_stay')->nullable();
            $table->unsignedSmallInteger('max_stay')->nullable();
            // Advance purchase: days between booking and arrival.
            $table->unsignedSmallInteger('min_advance_days')->nullable();
            $table->unsignedSmallInteger('max_advance_days')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['rate_plan_id', 'room_type_id', 'date'], 'uq_rate_restrictions');
            $table->index(['property_id', 'date'], 'ix_rate_restrictions_prop_date');
        });

        // Bumped on every calendar change: part of the grid version used for If-Match (spec §8.1).
        Schema::table('rate_plans', function (Blueprint $table) {
            $table->unsignedInteger('calendar_version')->default(0)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('rate_plans', function (Blueprint $table) {
            $table->dropColumn('calendar_version');
        });

        Schema::dropIfExists('rate_restrictions');
        Schema::dropIfExists('rate_prices');
    }
};
