<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('deactivated_at')->nullable();
        });

        DB::table('users')->where('is_active', false)->whereNotNull('email_verified_at')
            ->update(['deactivated_at' => now()]);
        if (config('session.driver') === 'database') {
            DB::table('users')->where('must_change_password', true)->select('id')->chunkById(100, function ($users) {
                DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                    ->whereIn('user_id', $users->pluck('id'))->delete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('deactivated_at'));
    }
};
