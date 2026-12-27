<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('printing_presses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('invite_code', 20)->unique();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('mobile', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('gstin', 20)->nullable();
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('logo_path')->nullable();
            $table->string('status', 20)->default('active')->index(); // active | suspended
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('printing_press_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('printing_press_id')->constrained('printing_presses')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 20)->default('staff'); // owner | staff
            $table->timestamps();

            $table->unique(['printing_press_id', 'user_id']);
        });

        Schema::create('organization_press', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained('schools')->cascadeOnDelete();
            $table->foreignId('printing_press_id')->constrained('printing_presses')->cascadeOnDelete();
            $table->string('linked_via', 20)->default('created'); // created | invite_link | code
            $table->string('status', 20)->default('active')->index(); // active | revoked
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'printing_press_id']);
        });

        Schema::table('schools', function (Blueprint $table) {
            if (! Schema::hasColumn('schools', 'type')) {
                $table->string('type', 30)->default('school')->after('name');
            }
            if (! Schema::hasColumn('schools', 'created_by_press_id')) {
                $table->foreignId('created_by_press_id')
                    ->nullable()
                    ->after('template_id')
                    ->constrained('printing_presses')
                    ->nullOnDelete();
            }
        });

        Schema::table('exports', function (Blueprint $table) {
            if (! Schema::hasColumn('exports', 'printing_press_id')) {
                $table->foreignId('printing_press_id')
                    ->nullable()
                    ->after('school_id')
                    ->constrained('printing_presses')
                    ->nullOnDelete();
            }
        });

        if (Schema::hasTable('roles')) {
            $exists = DB::table('roles')->where('slug', 'printing_press')->exists();
            if (! $exists) {
                DB::table('roles')->insert([
                    'name' => 'Printing Press',
                    'slug' => 'printing_press',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('exports', function (Blueprint $table) {
            if (Schema::hasColumn('exports', 'printing_press_id')) {
                $table->dropConstrainedForeignId('printing_press_id');
            }
        });

        Schema::table('schools', function (Blueprint $table) {
            if (Schema::hasColumn('schools', 'created_by_press_id')) {
                $table->dropConstrainedForeignId('created_by_press_id');
            }
            if (Schema::hasColumn('schools', 'type')) {
                $table->dropColumn('type');
            }
        });

        Schema::dropIfExists('organization_press');
        Schema::dropIfExists('printing_press_users');
        Schema::dropIfExists('printing_presses');
    }
};
