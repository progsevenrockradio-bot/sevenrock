<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('producer_portal_invitations')) {
            Schema::create('producer_portal_invitations', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('master_program_id')->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('email', 255)->index();
                $table->string('account_mode', 32)->default('needs_password_setup');
                $table->string('status', 20)->default('sent');
                $table->text('error_message')->nullable();
                $table->unsignedBigInteger('sent_by_user_id')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'password_setup_required')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('password_setup_required')->default(false)->after('is_conductor');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('producer_portal_invitations');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'password_setup_required')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('password_setup_required');
            });
        }
    }
};
