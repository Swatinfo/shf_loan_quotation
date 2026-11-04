<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organisation hierarchy schema: Region → Zone → Branch, plus role levels.
 *
 * - roles.hierarchy_level: 1 = staff (MA/BSE/CSE), 3 = Branch Head, 4 = Zonal Head,
 *   5 = Regional Head, 6 = BDH, 7 = Managing Director; null = outside the hierarchy.
 * - user_zones / user_regions: which zones / regions a user belongs to. A Zonal Head's
 *   branch scope is every branch of their zones; a Regional Head's is every branch of
 *   every zone in their regions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->unsignedTinyInteger('hierarchy_level')->nullable()->after('is_system');
        });

        Schema::create('regions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('code', 20)->nullable()->unique();
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
            $table->string('name')->unique();
            $table->string('code', 20)->nullable()->unique();
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->foreignId('zone_id')->nullable()->after('location_id')->constrained('zones')->nullOnDelete();
        });

        Schema::create('user_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('zone_id')->constrained('zones')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'zone_id']);
        });

        Schema::create('user_regions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('region_id')->constrained('regions')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'region_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_regions');
        Schema::dropIfExists('user_zones');

        Schema::table('branches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('zone_id');
        });

        Schema::dropIfExists('zones');
        Schema::dropIfExists('regions');

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('hierarchy_level');
        });
    }
};
