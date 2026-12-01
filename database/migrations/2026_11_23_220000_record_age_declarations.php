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
            $table->enum('age_declaration', ['unknown', 'self_declared_adult', 'underage'])->default('unknown');
            $table->timestamp('age_declared_at')->nullable();
            $table->string('age_policy_version', 32)->nullable();
        });
        Schema::table('adult_eligibility_events', fn (Blueprint $table) => $table->string('policy_version', 32)->nullable());

        // Historical events establish the answer and timestamp, but no accepted policy version.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("
                UPDATE users
                SET age_declaration = CASE WHEN declaration.reason = 'self_declared_underage' THEN 'underage' ELSE 'self_declared_adult' END,
                    age_declared_at = declaration.created_at,
                    adult_eligibility_status = CASE WHEN declaration.reason = 'self_declared_underage' THEN 'rejected' ELSE users.adult_eligibility_status END
                FROM (
                    SELECT user_id, COALESCE(
                        MAX(CASE WHEN reason = 'self_declared_underage' THEN id END),
                        MAX(CASE WHEN reason = 'self_declared_adult' THEN id END)
                    ) AS declaration_id
                    FROM adult_eligibility_events
                    WHERE policy_version IS NULL AND reason IN ('self_declared_adult', 'self_declared_underage')
                    GROUP BY user_id
                ) AS history
                JOIN adult_eligibility_events AS declaration ON declaration.id = history.declaration_id
                WHERE history.user_id = users.id
            ");

            return;
        }

        DB::statement("
            UPDATE users
            JOIN (
                SELECT user_id, COALESCE(
                    MAX(CASE WHEN reason = 'self_declared_underage' THEN id END),
                    MAX(CASE WHEN reason = 'self_declared_adult' THEN id END)
                ) AS declaration_id
                FROM adult_eligibility_events
                WHERE policy_version IS NULL AND reason IN ('self_declared_adult', 'self_declared_underage')
                GROUP BY user_id
            ) AS history ON history.user_id = users.id
            JOIN adult_eligibility_events AS declaration ON declaration.id = history.declaration_id
            SET users.age_declaration = IF(declaration.reason = 'self_declared_underage', 'underage', 'self_declared_adult'),
                users.age_declared_at = declaration.created_at,
                users.adult_eligibility_status = IF(declaration.reason = 'self_declared_underage', 'rejected', users.adult_eligibility_status)
        ");
    }

    public function down(): void
    {
        Schema::table('adult_eligibility_events', fn (Blueprint $table) => $table->dropColumn('policy_version'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['age_declaration', 'age_declared_at', 'age_policy_version']));
    }
};
